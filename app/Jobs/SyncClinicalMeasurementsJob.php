<?php

namespace App\Jobs;

use App\Models\ClinicalRecordSync;
use App\Models\OpenmrsPatientLink;
use App\Models\User;
use App\Services\OpenMrsService;
use App\Services\OpenMrsVitalSignsService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SyncClinicalMeasurementsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Tidak melakukan blind retry otomatis tanpa melewati pemeriksaan status database
     * dan rekonsiliasi Encounter/Observation di OpenMRS.
     */
    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $syncId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'openmrs-sync-clinical-record-'.$this->syncId;
    }

    public function handle(
        OpenMrsService $openMrs,
        OpenMrsVitalSignsService $vitalSignsService,
    ): void {
        // Tahap 1: Lock baris clinical_record_syncs, validasi user & patient link, klaim status `processing`
        $claim = DB::transaction(function (): ?array {
            $sync = ClinicalRecordSync::query()
                ->whereKey($this->syncId)
                ->lockForUpdate()
                ->first();

            if ($sync === null) {
                return null;
            }

            if ($sync->sync_status !== ClinicalRecordSync::StatusPending) {
                return null;
            }

            if ($sync->encounter_uuid !== null) {
                $sync->forceFill([
                    'sync_status' => ClinicalRecordSync::StatusSynced,
                    'synced_at' => $sync->synced_at ?? now(),
                ])->save();

                return null;
            }

            $user = User::query()
                ->whereKey($sync->user_id)
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                return null;
            }

            if ($user->openmrs_consent_at === null) {
                $sync->forceFill([
                    'last_error_code' => OpenMrsVitalSignsService::ERROR_CONSENT_MISSING,
                ])->save();

                return null;
            }

            $link = OpenmrsPatientLink::query()
                ->where('user_id', $user->user_id)
                ->lockForUpdate()
                ->first();

            $patientUuid = ($link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid) && $link->patient_uuid !== '')
                ? $link->patient_uuid
                : null;

            if ($patientUuid === null) {
                $sync->forceFill([
                    'last_error_code' => OpenMrsVitalSignsService::ERROR_PATIENT_UNLINKED,
                ])->save();

                return null;
            }

            $payload = is_array($sync->payload) ? $sync->payload : [];
            $personUuid = is_string($link->person_uuid) && $link->person_uuid !== '' ? $link->person_uuid : null;

            $sync->forceFill([
                'patient_uuid' => $patientUuid,
                'sync_status' => ClinicalRecordSync::StatusProcessing,
                'attempt_count' => $sync->attempt_count + 1,
                'last_attempt_at' => now(),
                'last_error_code' => null,
            ])->save();

            return [
                'user' => $user,
                'sync_id' => (int) $sync->id,
                'patient_uuid' => $patientUuid,
                'person_uuid' => $personUuid,
                'payload' => $payload,
            ];
        });

        if ($claim === null) {
            return;
        }

        /** @var User $user */
        $user = $claim['user'];
        $syncId = $claim['sync_id'];
        $patientUuid = $claim['patient_uuid'];
        $personUuid = $claim['person_uuid'];
        $payload = $claim['payload'];

        // Tahap 2: Validasi prasyarat konfigurasi UUID Concept, Encounter Type, dan Provider sebelum menghubungi OpenMRS
        try {
            $vitalSignsService->validatePrerequisitesForPayload($payload, $patientUuid, $personUuid);
            $config = $openMrs->getActiveConfig();
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);
            $this->markFailed($syncId, $errorCode);
            $openMrs->logIntegration($user, 'vital_signs_sync', 'SKIPPED', $errorCode);

            return;
        }

        // Tahap 3: Pre-flight GET reconciliation untuk mencegah duplikasi Encounter jika pernah dicoba sebelumnya
        try {
            $existing = $vitalSignsService->findMatchingEncounter($config, $patientUuid, $payload);
            if ($existing !== null) {
                $this->markSynced($syncId, $existing['encounter_uuid'], $existing['observation_uuids']);
                $openMrs->logIntegration($user, 'vital_signs_sync', 'RECONCILED');

                return;
            }
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);
            if ($vitalSignsService->isDefinitivePreCreationFailure($errorCode) || $errorCode === OpenMrsVitalSignsService::ERROR_CONNECTION_FAILED) {
                $this->markFailed($syncId, $errorCode);
                $openMrs->logIntegration($user, 'vital_signs_sync', 'ERROR', $errorCode);

                return;
            }
        }

        // Tahap 4: Kirim POST `/ws/rest/v1/encounter` (Encounter + Observations dalam satu sesi)
        try {
            $created = $vitalSignsService->createVitalSignsEncounter($config, $patientUuid, $payload, $personUuid);
            $this->markSynced($syncId, $created['encounter_uuid'], $created['observation_uuids']);
            $openMrs->logIntegration($user, 'vital_signs_sync', 'SUCCESS');
        } catch (Throwable $e) {
            $errorCode = $this->normalizeErrorCode($e);

            if ($vitalSignsService->isDefinitivePreCreationFailure($errorCode)) {
                $this->markFailed($syncId, $errorCode);
                $openMrs->logIntegration($user, 'vital_signs_sync', 'ERROR', $errorCode);

                return;
            }

            // Timeout, 5xx, atau respons tidak valid setelah POST dikirim: coba rekonsiliasi lewat GET
            try {
                $reconciled = $vitalSignsService->findMatchingEncounter($config, $patientUuid, $payload);
                if ($reconciled !== null) {
                    $this->markSynced($syncId, $reconciled['encounter_uuid'], $reconciled['observation_uuids']);
                    $openMrs->logIntegration($user, 'vital_signs_sync', 'RECONCILED');

                    return;
                }
            } catch (Throwable) {
                // Jatuh ke needs_reconciliation
            }

            $this->markNeedsReconciliation($syncId, $errorCode);
            $openMrs->logIntegration($user, 'vital_signs_sync', 'UNCERTAIN', $errorCode);
        }
    }

    /**
     * @param  array<string, string>  $observationUuids
     */
    private function markSynced(int $syncId, string $encounterUuid, array $observationUuids): void
    {
        DB::transaction(function () use ($syncId, $encounterUuid, $observationUuids): void {
            $sync = ClinicalRecordSync::query()->whereKey($syncId)->lockForUpdate()->first();
            if ($sync === null) {
                return;
            }

            $sync->forceFill([
                'encounter_uuid' => $encounterUuid,
                'observation_uuids' => $observationUuids,
                'sync_status' => ClinicalRecordSync::StatusSynced,
                'synced_at' => now(),
                'last_error_code' => null,
            ])->save();
        });
    }

    private function markFailed(int $syncId, string $errorCode): void
    {
        DB::transaction(function () use ($syncId, $errorCode): void {
            $sync = ClinicalRecordSync::query()->whereKey($syncId)->lockForUpdate()->first();
            if ($sync === null) {
                return;
            }

            $sync->forceFill([
                'sync_status' => ClinicalRecordSync::StatusFailed,
                'last_error_code' => $errorCode,
            ])->save();
        });
    }

    private function markNeedsReconciliation(int $syncId, string $errorCode): void
    {
        DB::transaction(function () use ($syncId, $errorCode): void {
            $sync = ClinicalRecordSync::query()->whereKey($syncId)->lockForUpdate()->first();
            if ($sync === null) {
                return;
            }

            $sync->forceFill([
                'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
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
