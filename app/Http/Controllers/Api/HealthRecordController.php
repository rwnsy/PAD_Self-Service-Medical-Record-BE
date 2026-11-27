<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexHealthRecordRequest;
use App\Http\Requests\StoreHealthRecordRequest;
use App\Http\Requests\UpdateHealthRecordRequest;
use App\Models\ClinicalRecordSync;
use App\Models\HealthRecord;
use App\Models\OpenmrsPatientLink;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\OpenMrsService;
use App\Services\OpenMrsVitalSignsService;
use App\Services\SelfAssessmentService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class HealthRecordController extends Controller
{
    public function index(IndexHealthRecordRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = $request->user()->healthRecords();

        if (Schema::hasTable('clinical_record_syncs')) {
            $query->with('clinicalRecordSync');
        }

        $healthRecords = $query
            ->when(
                isset($validated['recorded_from']),
                fn ($query) => $query->where(
                    'recorded_at',
                    '>=',
                    Carbon::parse($validated['recorded_from'], 'Asia/Jakarta')->startOfDay(),
                ),
            )
            ->when(
                isset($validated['recorded_to']),
                fn ($query) => $query->where(
                    'recorded_at',
                    '<',
                    Carbon::parse($validated['recorded_to'], 'Asia/Jakarta')->startOfDay()->addDay(),
                ),
            )
            ->when(
                isset($validated['warning_status']),
                fn ($query) => $query->where('warning_status', $validated['warning_status']),
            )
            ->orderByDesc('recorded_at')
            ->paginate($validated['per_page'] ?? 15);

        return $this->success('Health record history retrieved successfully.', $healthRecords);
    }

    public function store(StoreHealthRecordRequest $request, SelfAssessmentService $selfAssessment): JsonResponse
    {
        $validated = $request->validated();

        $calculated = $selfAssessment->calculate([
            'height' => $validated['height'] ?? null,
            'weight' => $validated['weight'] ?? null,
            'systolic' => $validated['systolic'] ?? null,
            'diastolic' => $validated['diastolic'] ?? null,
        ]);

        $bmiFullPrecision = $calculated['_bmi_full_precision'];
        unset($calculated['_bmi_full_precision']);

        $healthRecord = $request->user()->healthRecords()->create([
            ...$validated,
            ...$calculated,
            'bmi_category' => $selfAssessment->bmiCategory($bmiFullPrecision),
        ]);

        try {
            app(OpenMrsVitalSignsService::class)->scheduleSyncForHealthRecord($request->user(), $healthRecord);
            if (Schema::hasTable('clinical_record_syncs')) {
                $healthRecord->load('clinicalRecordSync');
            }
        } catch (Throwable) {
            // Kegagalan inisialisasi outbox tidak boleh menggagalkan penyimpanan catatan lokal.
        }

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($request->user()->user_id, 'HEALTH_RECORD_CREATE', "Health record #{$healthRecord->health_record_id} created.");

        return $this->success('Health record created successfully.', $healthRecord, 201);
    }

    public function show(Request $request, int $healthRecordId): JsonResponse
    {
        $healthRecord = $this->findOwnedHealthRecord($request, $healthRecordId);

        if ($healthRecord === null) {
            return $this->failure('Health record not found.', 404);
        }

        if (Schema::hasTable('clinical_record_syncs')) {
            $healthRecord->load('clinicalRecordSync');
        }

        return $this->success('Health record retrieved successfully.', $healthRecord);
    }

    public function update(
        UpdateHealthRecordRequest $request,
        int $healthRecordId,
        SelfAssessmentService $selfAssessment,
    ): JsonResponse {
        $healthRecord = $this->findOwnedHealthRecord($request, $healthRecordId);

        if ($healthRecord === null) {
            return $this->failure('Health record not found.', 404);
        }

        $sync = Schema::hasTable('clinical_record_syncs')
            ? ClinicalRecordSync::query()
                ->where('health_record_id', $healthRecord->health_record_id)
                ->where('sync_status', '!=', ClinicalRecordSync::StatusVoided)
                ->latest('id')
                ->first()
            : null;

        if ($sync !== null && in_array($sync->sync_status, [
            ClinicalRecordSync::StatusProcessing,
            ClinicalRecordSync::StatusNeedsReconciliation,
        ], true)) {
            return $this->failure(
                'Catatan kesehatan sedang dalam proses sinkronisasi atau rekonsiliasi dengan OpenMRS dan belum dapat diubah saat ini.',
                409,
            );
        }

        $wasSyncedToOpenMrs = $sync !== null
            && $sync->sync_status === ClinicalRecordSync::StatusSynced
            && is_string($sync->encounter_uuid)
            && $sync->encounter_uuid !== '';

        $validated = $request->validated();

        $calculated = $selfAssessment->calculate([
            'height' => $validated['height'] ?? $healthRecord->height,
            'weight' => $validated['weight'] ?? $healthRecord->weight,
            'systolic' => $validated['systolic'] ?? $healthRecord->systolic,
            'diastolic' => $validated['diastolic'] ?? $healthRecord->diastolic,
        ]);

        $bmiFullPrecision = $calculated['_bmi_full_precision'];
        unset($calculated['_bmi_full_precision']);

        $targetAttributes = [
            ...$validated,
            ...$calculated,
            'bmi_category' => $selfAssessment->bmiCategory($bmiFullPrecision),
        ];

        $openMrs = app(OpenMrsService::class);
        $vitalSignsService = app(OpenMrsVitalSignsService::class);
        $revisionIdempotencyKey = null;
        $vitalSignsEnabled = (bool) config('services.openmrs.vital_signs.enabled', false);

        if ($wasSyncedToOpenMrs && $sync !== null) {
            $revisionIdempotencyKey = $vitalSignsService->nextRevisionIdempotencyKey((int) $healthRecord->health_record_id);
        }

        // Jika catatan sudah tersinkron ke OpenMRS, gunakan protokol Two-Phase Outbox Intent & Void:
        // 1. Commit status needs_reconciliation ('void_in_progress') beserta UUID Encounter lama & target perubahan ke DB lokal.
        // 2. Panggil DELETE (soft-void dengan reason) ke OpenMRS.
        // 3. Jika timeout/5xx, verifikasi status Encounter via GET sebelum menentukan apakah masih aktif atau butuh rekonsiliasi.
        if ($wasSyncedToOpenMrs && $sync !== null && $vitalSignsEnabled) {
            $oldEncounterUuid = (string) $sync->encounter_uuid;
            $voidReason = OpenMrsVitalSignsService::DEFAULT_VOID_REASON_UPDATE;

            try {
                $sync = $vitalSignsService->beginDistributedVoidIntent(
                    $sync,
                    'update',
                    $voidReason,
                    $targetAttributes,
                    $revisionIdempotencyKey,
                );
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'sync_conflict') {
                    return $this->failure(
                        'Catatan kesehatan sedang dalam proses sinkronisasi atau rekonsiliasi dengan OpenMRS dan belum dapat diubah saat ini.',
                        409,
                    );
                }

                throw $e;
            }

            $config = null;
            try {
                $config = $openMrs->getActiveConfig();
                $vitalSignsService->voidEncounter($config, $oldEncounterUuid, $voidReason);
                $openMrs->logIntegration($request->user(), 'vital_signs_void', 'SUCCESS');
            } catch (Throwable $e) {
                $errorTag = $e instanceof RuntimeException ? $e->getMessage() : 'unexpected_error';

                if ($config === null || $vitalSignsService->isDefinitivePreVoidFailure($errorTag)) {
                    $vitalSignsService->revertVoidIntentWhenRemoteStillActive($sync);
                    $openMrs->logIntegration($request->user(), 'vital_signs_void', 'ERROR', $errorTag);

                    return $this->failure(
                        'Gagal membatalkan (void) Encounter lama di OpenMRS. Perubahan dibatalkan agar riwayat klinis tetap konsisten.',
                        503,
                    );
                }

                // Pada timeout atau 5xx setelah request DELETE dikirim, periksa apakah OpenMRS sebenarnya sudah melakukan void
                $remoteStatus = $vitalSignsService->tryCheckEncounterVoidStatus($config, $oldEncounterUuid);
                if ($remoteStatus === 'active') {
                    $vitalSignsService->revertVoidIntentWhenRemoteStillActive($sync);
                    $openMrs->logIntegration($request->user(), 'vital_signs_void', 'ERROR', $errorTag);

                    return $this->failure(
                        'Gagal membatalkan (void) Encounter lama di OpenMRS. Perubahan dibatalkan agar riwayat klinis tetap konsisten.',
                        503,
                    );
                }

                if ($remoteStatus === 'unknown') {
                    $sync->forceFill([
                        'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                        'last_error_code' => 'void_timeout_needs_reconciliation',
                    ])->save();
                    $openMrs->logIntegration($request->user(), 'vital_signs_void', 'UNCERTAIN', $errorTag);

                    return $this->failure(
                        'Status pembatalan (void) Encounter di OpenMRS belum dapat dipastikan akibat gangguan koneksi. Catatan ditandai untuk rekonsiliasi.',
                        503,
                        [
                            'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                            'encounter_uuid' => $oldEncounterUuid,
                        ],
                    );
                }

                // $remoteStatus === 'voided': OpenMRS ternyata sudah berhasil melakukan void sebelum timeout!
                $openMrs->logIntegration($request->user(), 'vital_signs_void', 'RECONCILED');
            }

            // Catat bahwa void di OpenMRS sudah terkonfirmasi sebelum mutasi database lokal dijalankan
            $sync = $vitalSignsService->markRemoteVoidConfirmed($sync);
        }

        // Tahap 3: Jalankan mutasi database lokal PostgreSQL
        try {
            $freshRecord = DB::transaction(function () use ($healthRecord, $targetAttributes, $wasSyncedToOpenMrs, $vitalSignsEnabled, $vitalSignsService, $revisionIdempotencyKey, $sync): ?HealthRecord {
                $healthRecord->update($targetAttributes);

                if ($wasSyncedToOpenMrs && $sync !== null && ! $vitalSignsEnabled) {
                    $vitalSignsService->markVoidDeferredWhileDisabled(
                        $sync,
                        'update',
                        OpenMrsVitalSignsService::DEFAULT_VOID_REASON_UPDATE,
                        $targetAttributes,
                        $revisionIdempotencyKey,
                    );
                } elseif ($wasSyncedToOpenMrs && $sync !== null) {
                    $payload = is_array($sync->payload) ? $sync->payload : [];
                    if (is_array($payload['_reconciliation'] ?? null)) {
                        $payload['_reconciliation']['local_mutation_applied'] = true;
                    }

                    $sync->forceFill([
                        'payload' => $payload,
                        'sync_status' => ClinicalRecordSync::StatusVoided,
                        'last_error_code' => null,
                    ])->save();
                }

                return $healthRecord->fresh();
            });
        } catch (Throwable) {
            if ($wasSyncedToOpenMrs && $sync !== null) {
                try {
                    $sync->forceFill([
                        'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                        'last_error_code' => 'local_commit_failed_after_void',
                    ])->save();
                } catch (Throwable) {
                    // Jika koneksi DB sedang terputus, baris sudah berada pada status needs_reconciliation ('void_confirmed_local_pending')
                }
                $openMrs->logIntegration($request->user(), 'vital_signs_void', 'UNCERTAIN', 'local_commit_failed_after_void');
            }

            return $this->failure(
                'Encounter lama di OpenMRS telah dibatalkan (void), namun pembaruan database lokal gagal dan telah ditandai untuk rekonsiliasi.',
                503,
                [
                    'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                    'encounter_uuid' => $sync?->encounter_uuid,
                ],
            );
        }

        if (Schema::hasTable('clinical_record_syncs') && $freshRecord !== null) {
            if ($wasSyncedToOpenMrs && $sync !== null) {
                $vitalSignsService->scheduleSyncForHealthRecord(
                    $request->user(),
                    $freshRecord,
                    isRevision: true,
                    explicitIdempotencyKey: $revisionIdempotencyKey,
                );
            } elseif ($sync !== null && in_array($sync->sync_status, [
                ClinicalRecordSync::StatusPending,
                ClinicalRecordSync::StatusFailed,
            ], true)) {
                $this->refreshPendingOutboxSync($request->user(), $freshRecord, $sync);
            } elseif ($sync === null) {
                $vitalSignsService->scheduleSyncForHealthRecord($request->user(), $freshRecord);
            }

            $freshRecord->load('clinicalRecordSync');
        }

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($request->user()->user_id, 'HEALTH_RECORD_UPDATE', "Health record #{$healthRecordId} updated.");

        return $this->success('Health record updated successfully.', $freshRecord);
    }

    public function destroy(Request $request, int $healthRecordId): JsonResponse
    {
        $healthRecord = $this->findOwnedHealthRecord($request, $healthRecordId);

        if ($healthRecord === null) {
            return $this->failure('Health record not found.', 404);
        }

        $sync = Schema::hasTable('clinical_record_syncs')
            ? ClinicalRecordSync::query()
                ->where('health_record_id', $healthRecord->health_record_id)
                ->where('sync_status', '!=', ClinicalRecordSync::StatusVoided)
                ->latest('id')
                ->first()
            : null;

        $wasSyncedToOpenMrs = $sync !== null
            && $sync->sync_status === ClinicalRecordSync::StatusSynced
            && is_string($sync->encounter_uuid)
            && $sync->encounter_uuid !== '';

        $openMrs = app(OpenMrsService::class);
        $vitalSignsService = app(OpenMrsVitalSignsService::class);
        $vitalSignsEnabled = (bool) config('services.openmrs.vital_signs.enabled', false);

        if ($sync !== null) {
            if (in_array($sync->sync_status, [
                ClinicalRecordSync::StatusProcessing,
                ClinicalRecordSync::StatusNeedsReconciliation,
            ], true)) {
                return $this->failure(
                    'Catatan kesehatan sedang dalam proses sinkronisasi atau rekonsiliasi dengan OpenMRS dan belum dapat dihapus saat ini.',
                    409,
                );
            }

            if ($wasSyncedToOpenMrs && $vitalSignsEnabled) {
                $oldEncounterUuid = (string) $sync->encounter_uuid;
                $voidReason = OpenMrsVitalSignsService::DEFAULT_VOID_REASON_DELETE;

                try {
                    $sync = $vitalSignsService->beginDistributedVoidIntent(
                        $sync,
                        'delete',
                        $voidReason,
                    );
                } catch (RuntimeException $e) {
                    if ($e->getMessage() === 'sync_conflict') {
                        return $this->failure(
                            'Catatan kesehatan sedang dalam proses sinkronisasi atau rekonsiliasi dengan OpenMRS dan belum dapat dihapus saat ini.',
                            409,
                        );
                    }

                    throw $e;
                }

                $config = null;
                try {
                    $config = $openMrs->getActiveConfig();
                    $vitalSignsService->voidEncounter($config, $oldEncounterUuid, $voidReason);
                    $openMrs->logIntegration($request->user(), 'vital_signs_void', 'SUCCESS');
                } catch (Throwable $e) {
                    $errorTag = $e instanceof RuntimeException ? $e->getMessage() : 'unexpected_error';

                    if ($config === null || $vitalSignsService->isDefinitivePreVoidFailure($errorTag)) {
                        $vitalSignsService->revertVoidIntentWhenRemoteStillActive($sync);
                        $openMrs->logIntegration($request->user(), 'vital_signs_void', 'ERROR', $errorTag);

                        return $this->failure(
                            'Gagal membatalkan (void) Encounter di OpenMRS. Penghapusan dibatalkan agar data tidak mengalami desinkronisasi.',
                            503,
                        );
                    }

                    $remoteStatus = $vitalSignsService->tryCheckEncounterVoidStatus($config, $oldEncounterUuid);
                    if ($remoteStatus === 'active') {
                        $vitalSignsService->revertVoidIntentWhenRemoteStillActive($sync);
                        $openMrs->logIntegration($request->user(), 'vital_signs_void', 'ERROR', $errorTag);

                        return $this->failure(
                            'Gagal membatalkan (void) Encounter di OpenMRS. Penghapusan dibatalkan agar data tidak mengalami desinkronisasi.',
                            503,
                        );
                    }

                    if ($remoteStatus === 'unknown') {
                        $sync->forceFill([
                            'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                            'last_error_code' => 'void_timeout_needs_reconciliation',
                        ])->save();
                        $openMrs->logIntegration($request->user(), 'vital_signs_void', 'UNCERTAIN', $errorTag);

                        return $this->failure(
                            'Status pembatalan (void) Encounter di OpenMRS belum dapat dipastikan akibat gangguan koneksi. Catatan ditandai untuk rekonsiliasi.',
                            503,
                            [
                                'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                                'encounter_uuid' => $oldEncounterUuid,
                            ],
                        );
                    }

                    $openMrs->logIntegration($request->user(), 'vital_signs_void', 'RECONCILED');
                }

                $sync = $vitalSignsService->markRemoteVoidConfirmed($sync);
            }
        }

        try {
            DB::transaction(function () use ($healthRecord, $sync, $wasSyncedToOpenMrs, $vitalSignsEnabled, $vitalSignsService): void {
                if ($wasSyncedToOpenMrs && $sync !== null && ! $vitalSignsEnabled) {
                    $vitalSignsService->markVoidDeferredWhileDisabled(
                        $sync,
                        'delete',
                        OpenMrsVitalSignsService::DEFAULT_VOID_REASON_DELETE,
                    );
                } elseif ($sync !== null) {
                    $payload = is_array($sync->payload) ? $sync->payload : [];
                    if (is_array($payload['_reconciliation'] ?? null)) {
                        $payload['_reconciliation']['local_mutation_applied'] = true;
                    }

                    $sync->forceFill([
                        'payload' => $payload,
                        'sync_status' => ClinicalRecordSync::StatusVoided,
                        'last_error_code' => null,
                    ])->save();
                }

                $healthRecord->delete();
            });
        } catch (Throwable) {
            if ($wasSyncedToOpenMrs && $sync !== null) {
                try {
                    $sync->forceFill([
                        'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                        'last_error_code' => 'local_commit_failed_after_void',
                    ])->save();
                } catch (Throwable) {
                    // Baris sudah berstatus needs_reconciliation ('void_confirmed_local_pending')
                }
                $openMrs->logIntegration($request->user(), 'vital_signs_void', 'UNCERTAIN', 'local_commit_failed_after_void');
            }

            return $this->failure(
                'Encounter di OpenMRS telah dibatalkan (void), namun penghapusan database lokal gagal dan telah ditandai untuk rekonsiliasi.',
                503,
                [
                    'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                    'encounter_uuid' => $sync?->encounter_uuid,
                ],
            );
        }

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($request->user()->user_id, 'HEALTH_RECORD_DELETE', "Health record #{$healthRecordId} deleted.");

        return $this->success('Health record deleted successfully.');
    }

    /**
     * Ambil riwayat pengukuran tinggi, berat, BMI, dan tekanan darah langsung dari Encounter OpenMRS,
     * di mana BMI dihitung hanya dari pasangan tinggi & berat dalam sesi Encounter yang sama.
     */
    public function clinicalHistory(
        Request $request,
        OpenMrsService $openMrs,
        OpenMrsVitalSignsService $vitalSignsService,
    ): JsonResponse {
        $user = $request->user();
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));

        try {
            $config = $openMrs->getActiveConfig();
        } catch (RuntimeException) {
            return $this->failure('Layanan rekam medis klinik belum dikonfigurasi.', 503);
        }

        $link = Schema::hasTable('openmrs_patient_links')
            ? OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first()
            : null;

        if ($link === null
            || $link->status !== OpenmrsPatientLink::StatusLinked
            || ! is_string($link->patient_uuid)
            || $link->patient_uuid === ''
            || ($link->link_source === OpenmrsPatientLink::SourceSelfCreated && $user->openmrs_consent_at === null)) {
            return $this->success('Pasien belum terhubung ke OpenMRS.', [
                'items' => [],
                'bmi_trend' => [],
                'blood_pressure_trend' => [],
                'meta' => [
                    'patient_found' => false,
                    'source' => 'openmrs',
                    'page' => $page,
                    'per_page' => $perPage,
                    'has_more' => false,
                ],
            ]);
        }

        try {
            $history = $vitalSignsService->getClinicalVitalSignsHistory($config, $link->patient_uuid, $page, $perPage);
            $openMrs->logIntegration($user, 'vital_signs_fetch', 'SUCCESS');
        } catch (Throwable $e) {
            $errorTag = $e instanceof RuntimeException ? $e->getMessage() : 'unexpected_error';
            $openMrs->logIntegration($user, 'vital_signs_fetch', 'ERROR', $errorTag);

            return $this->failure('Gagal mengambil riwayat tanda vital dari OpenMRS.', 503);
        }

        return $this->success('Riwayat tanda vital klinik berhasil diambil.', [
            'items' => $history['items'],
            'bmi_trend' => $history['bmi_trend'],
            'blood_pressure_trend' => $history['blood_pressure_trend'],
            'meta' => [
                'patient_found' => true,
                'source' => 'openmrs',
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $history['has_more'],
            ],
        ]);
    }

    /**
     * Lihat daftar status sinkronisasi pengukuran klinis (`clinical_record_syncs`) milik user.
     */
    public function syncStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));

        $syncs = ClinicalRecordSync::query()
            ->where('user_id', $user->user_id)
            ->orderByDesc('id')
            ->paginate($perPage);

        return $this->success('Clinical record synchronization status retrieved successfully.', $syncs);
    }

    private function findOwnedHealthRecord(Request $request, int $healthRecordId): ?HealthRecord
    {
        return $request->user()
            ->healthRecords()
            ->whereKey($healthRecordId)
            ->first();
    }

    private function refreshPendingOutboxSync(
        User $user,
        HealthRecord $healthRecord,
        ClinicalRecordSync $sync,
    ): void {
        $hasBmi = $healthRecord->height !== null && $healthRecord->weight !== null;
        $hasBp = $healthRecord->systolic !== null && $healthRecord->diastolic !== null;

        $recordType = match (true) {
            $hasBmi && $hasBp => ClinicalRecordSync::TypeCombinedVitals,
            $hasBmi => ClinicalRecordSync::TypeBmi,
            default => ClinicalRecordSync::TypeBloodPressure,
        };

        $recordedAt = $healthRecord->recorded_at instanceof \DateTimeInterface
            ? Carbon::instance($healthRecord->recorded_at)->setTimezone('Asia/Jakarta')->toIso8601String()
            : Carbon::parse((string) $healthRecord->recorded_at, 'Asia/Jakarta')->toIso8601String();

        $payload = [
            'health_record_id' => (int) $healthRecord->health_record_id,
            'height' => $healthRecord->height !== null ? (float) $healthRecord->height : null,
            'weight' => $healthRecord->weight !== null ? (float) $healthRecord->weight : null,
            'bmi' => $healthRecord->bmi !== null ? (float) $healthRecord->bmi : null,
            'bmi_category' => $healthRecord->bmi_category,
            'systolic' => $healthRecord->systolic !== null ? (int) $healthRecord->systolic : null,
            'diastolic' => $healthRecord->diastolic !== null ? (int) $healthRecord->diastolic : null,
            'blood_pressure_unit' => $hasBp ? 'mmHg' : null,
            'warning_status' => $healthRecord->warning_status,
            'recorded_at' => $recordedAt,
        ];

        $link = Schema::hasTable('openmrs_patient_links')
            ? OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first()
            : null;

        $patientUuid = ($link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid) && $link->patient_uuid !== '')
            ? $link->patient_uuid
            : $sync->patient_uuid;

        $sync->forceFill([
            'patient_uuid' => $patientUuid,
            'record_type' => $recordType,
            'payload' => $payload,
            'sync_status' => ClinicalRecordSync::StatusPending,
            'last_error_code' => null,
        ])->save();

        if ((bool) config('services.openmrs.vital_signs.enabled', false)
            && $patientUuid !== null
            && $user->openmrs_consent_at !== null) {
            app(OpenMrsVitalSignsService::class)->dispatchSyncForOutboxRecord($user, $sync);
        }
    }

    private function success(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    private function failure(string $message, int $status, mixed $data = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
