<?php

namespace App\Services;

use App\Jobs\ProvisionOpenMrsPatientJob;
use App\Jobs\SyncOpenMrsPatientDemographicsJob;
use App\Models\OpenmrsConfig;
use App\Models\OpenmrsPatientLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PatientProvisioningService
{
    public function __construct(
        private readonly OpenMrsPatientService $patientService,
        private readonly OpenMrsService $openMrs,
    ) {}

    /**
     * Periksa apakah profil demografis wajib untuk pembuatan Patient OpenMRS sudah lengkap:
     * - user sudah terdaftar di database
     * - name (non-kosong, max 255)
     * - gender (`MALE` atau `FEMALE`)
     * - date_of_birth (valid date di masa lalu, setelah 1900-01-01)
     */
    public function isDemographicProfileComplete(User $user): bool
    {
        if (! $user->exists || $user->user_id === null) {
            return false;
        }

        $name = trim((string) $user->name);
        $gender = strtoupper(trim((string) $user->gender));
        $dob = $user->date_of_birth;

        if ($name === '' || mb_strlen($name) > 255) {
            return false;
        }

        if (! in_array($gender, ['MALE', 'FEMALE'], true)) {
            return false;
        }

        if ($dob === null) {
            return false;
        }

        $dobString = $dob->format('Y-m-d');

        return $dobString > '1900-01-01' && $dobString <= now()->format('Y-m-d');
    }

    /**
     * Periksa apakah user sudah memberikan persetujuan pemrosesan data ke OpenMRS.
     */
    public function hasOpenMrsConsent(User $user): bool
    {
        return $user->openmrs_consent_at !== null;
    }

    /**
     * Dipanggil saat user baru selesai registrasi: siapkan baris `openmrs_patient_links`
     * tanpa memicu request HTTP ke OpenMRS dan tanpa membuat registrasi gagal.
     */
    public function initializeForRegisteredUser(User $user): OpenmrsPatientLink
    {
        return DB::transaction(function () use ($user): OpenmrsPatientLink {
            $lockedUser = User::query()
                ->whereKey($user->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = OpenmrsPatientLink::query()
                ->where('user_id', $lockedUser->user_id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $initialStatus = $this->determinePreProvisioningStatus($lockedUser);

            return OpenmrsPatientLink::query()->create([
                'user_id' => $lockedUser->user_id,
                'status' => $initialStatus,
                'link_source' => OpenmrsPatientLink::SourceSelfCreated,
                'attempt_count' => 0,
            ]);
        });
    }

    /**
     * Evaluasi status kelengkapan profil & consent user setelah perubahan profil,
     * dan jadwalkan `ProvisionOpenMrsPatientJob` setelah transaksi commit apabila semua syarat terpenuhi.
     *
     * Aman terhadap pemanggilan berulang/bersamaan (row-level lock pada user & mapping).
     */
    public function evaluateAndSchedule(User $user): OpenmrsPatientLink
    {
        $shouldDispatch = false;
        $shouldSyncDemographics = false;

        $link = DB::transaction(function () use ($user, &$shouldDispatch, &$shouldSyncDemographics): OpenmrsPatientLink {
            $lockedUser = User::query()
                ->whereKey($user->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $link = OpenmrsPatientLink::query()
                ->where('user_id', $lockedUser->user_id)
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                $link = OpenmrsPatientLink::query()->create([
                    'user_id' => $lockedUser->user_id,
                    'status' => OpenmrsPatientLink::StatusAwaitingProfile,
                    'link_source' => OpenmrsPatientLink::SourceSelfCreated,
                    'attempt_count' => 0,
                ]);
            }

            if ($link->patient_uuid !== null) {
                if ($link->status !== OpenmrsPatientLink::StatusLinked) {
                    $link->forceFill(['status' => OpenmrsPatientLink::StatusLinked])->save();
                }

                if ($this->hasOpenMrsConsent($lockedUser)
                    && $this->isDemographicProfileComplete($lockedUser)
                    && (bool) config('services.openmrs.patient_provisioning.sync_demographics_on_update', false)) {
                    $shouldSyncDemographics = true;
                }

                return $link;
            }

            // Jika sudah linked, sedang provisioning, atau butuh rekonsiliasi: jangan ubah status dan jangan jadwalkan duplikat
            if (in_array($link->status, [
                OpenmrsPatientLink::StatusLinked,
                OpenmrsPatientLink::StatusProvisioning,
                OpenmrsPatientLink::StatusNeedsReconciliation,
            ], true)) {
                return $link;
            }

            if (! $this->isDemographicProfileComplete($lockedUser)) {
                if ($link->status !== OpenmrsPatientLink::StatusAwaitingProfile) {
                    $link->forceFill(['status' => OpenmrsPatientLink::StatusAwaitingProfile])->save();
                }

                return $link;
            }

            if (! $this->hasOpenMrsConsent($lockedUser)) {
                if ($link->status !== OpenmrsPatientLink::StatusAwaitingConsent) {
                    $link->forceFill(['status' => OpenmrsPatientLink::StatusAwaitingConsent])->save();
                }

                return $link;
            }

            // Jika sudah pending dan syarat profil + consent tetap terpenuhi, jangan dispatch job duplikat
            if ($link->status === OpenmrsPatientLink::StatusPending) {
                return $link;
            }

            // Hanya status yang diizinkan yang boleh bertransisi ke pending
            if (! in_array($link->status, [
                OpenmrsPatientLink::StatusAwaitingProfile,
                OpenmrsPatientLink::StatusAwaitingConsent,
                OpenmrsPatientLink::StatusFailed,
            ], true)) {
                return $link;
            }

            // Pastikan patient_identifier deterministik tersimpan sebelum Job dikirim
            $identifier = $link->patient_identifier ?: $this->patientService->generateIdentifier((int) $link->id);

            $link->forceFill([
                'patient_identifier' => $identifier,
                'status' => OpenmrsPatientLink::StatusPending,
            ])->save();

            $shouldDispatch = true;

            return $link;
        });

        if ($shouldDispatch) {
            $queueName = (string) config('services.openmrs.patient_provisioning.queue', 'default');

            ProvisionOpenMrsPatientJob::dispatch((int) $user->user_id)
                ->onQueue($queueName)
                ->afterCommit();
        } elseif ($shouldSyncDemographics) {
            $queueName = (string) config('services.openmrs.patient_provisioning.queue', 'default');

            SyncOpenMrsPatientDemographicsJob::dispatch((int) $user->user_id)
                ->onQueue($queueName)
                ->afterCommit();
        }

        return $link;
    }

    /**
     * Ringkasan status Patient OpenMRS dan persetujuan integrasi milik user yang sedang login.
     *
     * @return array<string, mixed>
     */
    public function getPatientStatusSummary(User $user): array
    {
        $link = OpenmrsPatientLink::query()
            ->where('user_id', $user->user_id)
            ->first();

        $profileComplete = $this->isDemographicProfileComplete($user);
        $consentGiven = $this->hasOpenMrsConsent($user);
        $status = $link?->status ?? ($profileComplete
            ? ($consentGiven ? OpenmrsPatientLink::StatusPending : OpenmrsPatientLink::StatusAwaitingConsent)
            : OpenmrsPatientLink::StatusAwaitingProfile);

        return [
            'user_id' => $user->user_id,
            'demographic_profile_complete' => $profileComplete,
            'consent_given' => $consentGiven,
            'consent_at' => $user->openmrs_consent_at?->toIso8601String(),
            'provisioning_status' => $status,
            'is_linked' => $link !== null
                && $link->status === OpenmrsPatientLink::StatusLinked
                && is_string($link->patient_uuid)
                && $link->patient_uuid !== '',
            'person_uuid_resolved' => $link !== null
                && is_string($link->person_uuid)
                && $link->person_uuid !== '',
            'patient_identifier' => $link?->patient_identifier,
            'link_source' => $link?->link_source,
            'attempt_count' => $link?->attempt_count ?? 0,
            'last_attempt_at' => $link?->last_attempt_at?->toIso8601String(),
            'last_error_code' => $link?->last_error_code,
        ];
    }

    /**
     * Rekonsiliasi aman via GET ke OpenMRS untuk record yang tertahan pada `needs_reconciliation`
     * atau `provisioning` yang tertinggal (stale) akibat worker berhenti mendadak.
     *
     * Tidak pernah mengirim POST secara langsung; selalu memverifikasi eksistensi Patient berdasarkan
     * `patient_identifier` lewat GET terlebih dahulu.
     *
     * @return 'already_linked'|'reconciled_linked'|'conflict'|'reconciliation_failed'|'awaiting_profile'|'awaiting_consent'|'requeued_pending'|'marked_failed'|'skipped'
     */
    public function reconcileAndRecoverLink(int $linkId, OpenmrsConfig $config, bool $requeueIfAbsent = true): string
    {
        $link = OpenmrsPatientLink::query()->with('user')->find($linkId);
        if ($link === null || $link->user === null) {
            return 'skipped';
        }

        if ($link->patient_uuid !== null || $link->status === OpenmrsPatientLink::StatusLinked) {
            if ($link->status !== OpenmrsPatientLink::StatusLinked) {
                $link->forceFill(['status' => OpenmrsPatientLink::StatusLinked])->save();
            }

            return 'already_linked';
        }

        if (! in_array($link->status, [
            OpenmrsPatientLink::StatusNeedsReconciliation,
            OpenmrsPatientLink::StatusProvisioning,
        ], true)) {
            return 'skipped';
        }

        $user = $link->user;
        $identifier = trim((string) $link->patient_identifier);

        if ($identifier !== '') {
            try {
                $foundIdentity = $this->patientService->findPatientIdentityByIdentifier($config, $identifier);
            } catch (Throwable $e) {
                $errorCode = $e instanceof RuntimeException && preg_match('/^[a-z0-9_]{2,64}$/', $e->getMessage()) === 1
                    ? $e->getMessage()
                    : 'reconciliation_failed';

                DB::transaction(function () use ($linkId, $errorCode): void {
                    $locked = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
                    if ($locked !== null && $locked->patient_uuid === null) {
                        $locked->forceFill([
                            'status' => OpenmrsPatientLink::StatusNeedsReconciliation,
                            'last_error_code' => $errorCode,
                        ])->save();
                    }
                });

                $this->openMrs->logIntegration($user, 'patient_provision', 'UNCERTAIN', $errorCode);

                return 'reconciliation_failed';
            }

            if ($foundIdentity !== null) {
                $foundUuid = $foundIdentity['uuid'];
                $foundPersonUuid = $foundIdentity['person_uuid'] ?? null;

                $linked = DB::transaction(function () use ($linkId, $foundUuid, $foundPersonUuid, $identifier): bool {
                    $locked = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
                    if ($locked === null) {
                        return false;
                    }

                    $conflict = OpenmrsPatientLink::query()
                        ->where('patient_uuid', $foundUuid)
                        ->whereKeyNot($linkId)
                        ->exists();

                    if ($conflict) {
                        $locked->forceFill([
                            'status' => OpenmrsPatientLink::StatusNeedsReconciliation,
                            'last_error_code' => 'uuid_already_linked',
                        ])->save();

                        return false;
                    }

                    $locked->forceFill([
                        'patient_uuid' => $foundUuid,
                        'person_uuid' => $foundPersonUuid ?? $locked->person_uuid,
                        'patient_identifier' => $identifier,
                        'status' => OpenmrsPatientLink::StatusLinked,
                        'verified_at' => null,
                        'verified_by' => null,
                        'last_error_code' => null,
                    ])->save();

                    return true;
                });

                if ($linked) {
                    $this->openMrs->logIntegration($user, 'patient_provision', 'RECONCILED');

                    return 'reconciled_linked';
                }

                $this->openMrs->logIntegration($user, 'patient_provision', 'CONFLICT', 'uuid_already_linked');

                return 'conflict';
            }
        }

        // Sampai di sini, GET ke OpenMRS berhasil (HTTP 200) dan memastikan Patient dengan identifier tersebut BELUM ada.
        $shouldDispatch = false;
        $outcome = DB::transaction(function () use ($linkId, $requeueIfAbsent, &$shouldDispatch): string {
            $lockedLink = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
            if ($lockedLink === null || $lockedLink->patient_uuid !== null) {
                return 'already_linked';
            }

            $lockedUser = User::query()->whereKey($lockedLink->user_id)->lockForUpdate()->first();
            if ($lockedUser === null) {
                return 'skipped';
            }

            if (! $this->isDemographicProfileComplete($lockedUser)) {
                $lockedLink->forceFill([
                    'status' => OpenmrsPatientLink::StatusAwaitingProfile,
                    'last_error_code' => OpenMrsPatientService::ERROR_PROFILE_INCOMPLETE,
                ])->save();

                return 'awaiting_profile';
            }

            if (! $this->hasOpenMrsConsent($lockedUser)) {
                $lockedLink->forceFill([
                    'status' => OpenmrsPatientLink::StatusAwaitingConsent,
                ])->save();

                return 'awaiting_consent';
            }

            if (! $requeueIfAbsent) {
                $lockedLink->forceFill([
                    'status' => OpenmrsPatientLink::StatusFailed,
                    'last_error_code' => 'reconciled_not_found',
                ])->save();

                return 'marked_failed';
            }

            $identifier = $lockedLink->patient_identifier ?: $this->patientService->generateIdentifier((int) $lockedLink->id);

            $lockedLink->forceFill([
                'patient_identifier' => $identifier,
                'status' => OpenmrsPatientLink::StatusPending,
                'last_error_code' => null,
            ])->save();

            $shouldDispatch = true;

            return 'requeued_pending';
        });

        if ($shouldDispatch) {
            $queueName = (string) config('services.openmrs.patient_provisioning.queue', 'default');

            ProvisionOpenMrsPatientJob::dispatch((int) $user->user_id)
                ->onQueue($queueName)
                ->afterCommit();
        }

        return $outcome;
    }

    private function determinePreProvisioningStatus(User $user): string
    {
        if (! $this->isDemographicProfileComplete($user)) {
            return OpenmrsPatientLink::StatusAwaitingProfile;
        }

        if (! $this->hasOpenMrsConsent($user)) {
            return OpenmrsPatientLink::StatusAwaitingConsent;
        }

        return OpenmrsPatientLink::StatusAwaitingProfile;
    }
}
