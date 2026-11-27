<?php

namespace App\Jobs;

use App\Models\ClinicalRecordSync;
use App\Models\OpenmrsPatientLink;
use App\Models\User;
use App\Services\OpenMrsPatientService;
use App\Services\OpenMrsService;
use App\Services\PatientProvisioningService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ProvisionOpenMrsPatientJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Jangan pernah mengulang Job secara otomatis oleh queue worker tanpa melewati
     * pemeriksaan status database dan rekonsiliasi identifier.
     */
    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $userId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'openmrs-provision-user-'.$this->userId;
    }

    public function handle(
        OpenMrsService $openMrs,
        OpenMrsPatientService $patientService,
        PatientProvisioningService $provisioningService,
    ): void {
        // Tahap 1: Lock baris user dan mapping, validasi ulang kelengkapan, klaim status `provisioning`
        $claim = DB::transaction(function () use ($patientService, $provisioningService): ?array {
            $user = User::query()
                ->whereKey($this->userId)
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                return null;
            }

            $link = OpenmrsPatientLink::query()
                ->where('user_id', $user->user_id)
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                return null;
            }

            // Hanya status `pending` yang boleh diklaim untuk dieksekusi
            if ($link->status !== OpenmrsPatientLink::StatusPending) {
                return null;
            }

            if ($link->patient_uuid !== null) {
                $link->forceFill(['status' => OpenmrsPatientLink::StatusLinked])->save();

                return null;
            }

            if (! $provisioningService->isDemographicProfileComplete($user)) {
                $link->forceFill([
                    'status' => OpenmrsPatientLink::StatusAwaitingProfile,
                    'last_error_code' => OpenMrsPatientService::ERROR_PROFILE_INCOMPLETE,
                ])->save();

                return null;
            }

            if (! $provisioningService->hasOpenMrsConsent($user)) {
                $link->forceFill([
                    'status' => OpenmrsPatientLink::StatusAwaitingConsent,
                ])->save();

                return null;
            }

            $identifier = $link->patient_identifier ?: $patientService->generateIdentifier((int) $link->id);

            $link->forceFill([
                'patient_identifier' => $identifier,
                'status' => OpenmrsPatientLink::StatusProvisioning,
                'attempt_count' => $link->attempt_count + 1,
                'last_attempt_at' => now(),
                'last_error_code' => null,
            ])->save();

            return [
                'user' => $user,
                'link_id' => (int) $link->id,
                'identifier' => $identifier,
            ];
        });

        if ($claim === null) {
            return;
        }

        /** @var User $user */
        $user = $claim['user'];
        $linkId = $claim['link_id'];
        $identifier = $claim['identifier'];

        // Tahap 2: Validasi prasyarat konfigurasi lokal sebelum menghubungi OpenMRS
        try {
            $patientService->validateProvisioningPrerequisites();
            $config = $openMrs->getActiveConfig();
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);
            $this->markFailed($linkId, $errorCode);
            $openMrs->logIntegration($user, 'patient_provision', 'SKIPPED', $errorCode);

            return;
        }

        // Tahap 3: Rekonsiliasi pre-flight jika pernah ada percobaan sebelumnya dengan identifier ini
        try {
            $existingIdentity = $patientService->findPatientIdentityByIdentifier($config, $identifier);
            if ($existingIdentity !== null) {
                if ($this->markLinked($linkId, $existingIdentity['uuid'], $identifier, $existingIdentity['person_uuid'])) {
                    $openMrs->logIntegration($user, 'patient_provision', 'RECONCILED');
                } else {
                    $this->markNeedsReconciliation($linkId, 'uuid_already_linked');
                    $openMrs->logIntegration($user, 'patient_provision', 'CONFLICT', 'uuid_already_linked');
                }

                return;
            }
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);
            if ($errorCode === OpenMrsPatientService::ERROR_PATIENT_AMBIGUOUS) {
                $this->markNeedsReconciliation($linkId, $errorCode);
                $openMrs->logIntegration($user, 'patient_provision', 'AMBIGUOUS', $errorCode);

                return;
            }
            // Jika pre-flight lookup gagal karena auth/config/koneksi (sebelum POST dikirim), aman ditandai failed
            if ($patientService->isDefinitivePreCreationFailure($errorCode) || $errorCode === OpenMrsPatientService::ERROR_CONNECTION_FAILED) {
                $this->markFailed($linkId, $errorCode);
                $openMrs->logIntegration($user, 'patient_provision', 'ERROR', $errorCode);

                return;
            }
        }

        // Tahap 4: Kirim POST `/ws/rest/v1/patient`
        try {
            $result = $patientService->createPatient($config, $user, $identifier);

            if ($this->markLinked($linkId, $result['uuid'], $identifier, $result['person_uuid'] ?? null)) {
                $openMrs->logIntegration($user, 'patient_provision', 'SUCCESS');
            } else {
                $this->markNeedsReconciliation($linkId, 'uuid_already_linked');
                $openMrs->logIntegration($user, 'patient_provision', 'CONFLICT', 'uuid_already_linked');
            }
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);

            if ($patientService->isDefinitivePreCreationFailure($errorCode)) {
                $this->markFailed($linkId, $errorCode);
                $openMrs->logIntegration($user, 'patient_provision', 'ERROR', $errorCode);

                return;
            }

            // Timeout, 5xx, invalid JSON, atau response tanpa UUID setelah POST dikirim:
            // coba rekonsiliasi sekali lewat GET berdasarkan identifier stabil
            try {
                $reconciledIdentity = $patientService->findPatientIdentityByIdentifier($config, $identifier);
                if ($reconciledIdentity !== null) {
                    if ($this->markLinked($linkId, $reconciledIdentity['uuid'], $identifier, $reconciledIdentity['person_uuid'])) {
                        $openMrs->logIntegration($user, 'patient_provision', 'RECONCILED');
                    } else {
                        $this->markNeedsReconciliation($linkId, 'uuid_already_linked');
                        $openMrs->logIntegration($user, 'patient_provision', 'CONFLICT', 'uuid_already_linked');
                    }

                    return;
                }
            } catch (Throwable) {
                // Abaikan error rekonsiliasi dan jatuh ke status needs_reconciliation
            }

            $this->markNeedsReconciliation($linkId, $errorCode);
            $openMrs->logIntegration($user, 'patient_provision', 'UNCERTAIN', $errorCode);
        }
    }

    private function markLinked(int $linkId, string $patientUuid, string $identifier, ?string $personUuid = null): bool
    {
        $userId = null;

        $linked = DB::transaction(function () use ($linkId, $patientUuid, $identifier, $personUuid, &$userId): bool {
            $link = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
            if ($link === null) {
                return false;
            }

            $conflictExists = OpenmrsPatientLink::query()
                ->where('patient_uuid', $patientUuid)
                ->whereKeyNot($linkId)
                ->exists();

            if ($conflictExists) {
                return false;
            }

            $link->forceFill([
                'patient_uuid' => $patientUuid,
                'person_uuid' => $personUuid ?? $link->person_uuid,
                'patient_identifier' => $identifier,
                'status' => OpenmrsPatientLink::StatusLinked,
                'verified_at' => null,
                'verified_by' => null,
                'last_error_code' => null,
            ])->save();

            $userId = (int) $link->user_id;

            return true;
        });

        if ($linked && $userId !== null && (bool) config('services.openmrs.vital_signs.enabled', false) && Schema::hasTable('clinical_record_syncs')) {
            $pendingSyncIds = ClinicalRecordSync::query()
                ->where('user_id', $userId)
                ->where('sync_status', ClinicalRecordSync::StatusPending)
                ->pluck('id')
                ->all();

            $queueName = (string) config('services.openmrs.vital_signs.queue', 'default');
            foreach ($pendingSyncIds as $syncId) {
                SyncClinicalMeasurementsJob::dispatch((int) $syncId)
                    ->onQueue($queueName)
                    ->afterCommit();
            }
        }

        return $linked;
    }

    private function markFailed(int $linkId, string $errorCode): void
    {
        DB::transaction(function () use ($linkId, $errorCode): void {
            $link = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
            if ($link === null) {
                return;
            }

            $link->forceFill([
                'status' => OpenmrsPatientLink::StatusFailed,
                'last_error_code' => $errorCode,
            ])->save();
        });
    }

    private function markNeedsReconciliation(int $linkId, string $errorCode): void
    {
        DB::transaction(function () use ($linkId, $errorCode): void {
            $link = OpenmrsPatientLink::query()->whereKey($linkId)->lockForUpdate()->first();
            if ($link === null) {
                return;
            }

            $link->forceFill([
                'status' => OpenmrsPatientLink::StatusNeedsReconciliation,
                'last_error_code' => $errorCode,
            ])->save();
        });
    }

    private function normalizeErrorCode(Throwable $e): string
    {
        if (! $e instanceof RuntimeException) {
            return 'unexpected_error';
        }

        $msg = $e->getMessage();

        if ($msg === 'OpenMRS integration is not configured.') {
            return 'openmrs_not_configured';
        }

        return preg_match('/^[a-z0-9_]{2,64}$/', $msg) === 1 ? $msg : 'unexpected_error';
    }
}
