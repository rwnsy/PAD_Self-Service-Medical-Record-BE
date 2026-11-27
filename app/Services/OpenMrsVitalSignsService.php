<?php

namespace App\Services;

use App\Jobs\SyncClinicalMeasurementsJob;
use App\Models\ClinicalRecordSync;
use App\Models\HealthRecord;
use App\Models\OpenmrsConfig;
use App\Models\OpenmrsPatientLink;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class OpenMrsVitalSignsService
{
    public const ERROR_NOT_ENABLED = 'vital_signs_not_enabled';

    public const ERROR_CONFIG_INCOMPLETE = 'vital_signs_config_incomplete';

    public const ERROR_PROVIDER_INVALID = 'vital_signs_provider_invalid';

    public const ERROR_PATIENT_UNLINKED = 'patient_not_linked';

    public const ERROR_CONSENT_MISSING = 'consent_missing';

    public const ERROR_PAYLOAD_INVALID = 'payload_invalid';

    public const ERROR_CONNECTION_FAILED = 'connection_failed';

    public const ERROR_INVALID_RESPONSE = 'invalid_response';

    public const DEFAULT_VOID_REASON_UPDATE = 'Updated by patient via Self-Service Medical Record';

    public const DEFAULT_VOID_REASON_DELETE = 'Deleted by patient via Self-Service Medical Record';

    public function __construct(
        private readonly OpenMrsService $openMrs,
        private readonly SelfAssessmentService $selfAssessment,
    ) {}

    /**
     * Buat baris outbox `clinical_record_syncs` untuk satu `HealthRecord` dan jadwalkan
     * `SyncClinicalMeasurementsJob` apabila user sudah memiliki consent aktif dan Patient UUID yang terhubung.
     */
    public function scheduleSyncForHealthRecord(
        User $user,
        HealthRecord $healthRecord,
        bool $isRevision = false,
        ?string $explicitIdempotencyKey = null,
    ): ?ClinicalRecordSync {
        if (! Schema::hasTable('clinical_record_syncs')) {
            return null;
        }

        $built = $this->buildOutboxRecordData($healthRecord);
        $recordType = $built['record_type'];
        $payload = $built['payload'];

        $link = Schema::hasTable('openmrs_patient_links')
            ? OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first()
            : null;

        $patientUuid = ($link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid) && $link->patient_uuid !== '')
            ? $link->patient_uuid
            : null;

        $sync = DB::transaction(function () use ($user, $healthRecord, $patientUuid, $recordType, $payload, $isRevision, $explicitIdempotencyKey): ClinicalRecordSync {
            if ($explicitIdempotencyKey !== null && $explicitIdempotencyKey !== '') {
                $idempotencyKey = $explicitIdempotencyKey;
            } elseif ($isRevision) {
                $existingCount = ClinicalRecordSync::query()
                    ->where('health_record_id', $healthRecord->health_record_id)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->count();

                $idempotencyKey = 'health-record-'.$healthRecord->health_record_id.'-rev-'.($existingCount + 1);
            } else {
                $idempotencyKey = 'health-record-'.$healthRecord->health_record_id;
            }

            $existing = ClinicalRecordSync::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return ClinicalRecordSync::query()->create([
                'user_id' => $user->user_id,
                'health_record_id' => $healthRecord->health_record_id,
                'patient_uuid' => $patientUuid,
                'record_type' => $recordType,
                'payload' => $payload,
                'idempotency_key' => $idempotencyKey,
                'sync_status' => ClinicalRecordSync::StatusPending,
                'attempt_count' => 0,
            ]);
        });

        if ((bool) config('services.openmrs.vital_signs.enabled', false)
            && $patientUuid !== null
            && $user->openmrs_consent_at !== null
            && $sync->sync_status === ClinicalRecordSync::StatusPending) {
            $this->dispatchSyncForOutboxRecord($user, $sync);
        }

        return $sync;
    }

    /**
     * Dispatch job sinkronisasi untuk baris outbox `clinical_record_syncs` dengan proteksi kegagalan broker queue:
     * bila dispatch gagal, lepaskan UniqueLock agar recovery tidak terblokir dan tandai `queue_dispatch_failed`.
     */
    public function dispatchSyncForOutboxRecord(User $user, ClinicalRecordSync $sync): bool
    {
        $job = new SyncClinicalMeasurementsJob((int) $sync->id);
        $queueName = (string) config('services.openmrs.vital_signs.queue', 'default');

        try {
            dispatch($job->onQueue($queueName)->afterCommit());

            return true;
        } catch (Throwable) {
            $this->releaseSyncJobUniqueLock($job);

            $sync->forceFill([
                'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                'last_error_code' => 'queue_dispatch_failed',
            ])->save();
            $this->openMrs->logIntegration($user, 'vital_signs_sync', 'ERROR', 'queue_dispatch_failed');

            return false;
        }
    }

    /**
     * Lepaskan UniqueLock cache milik SyncClinicalMeasurementsJob jika queue dispatch gagal
     * atau sebelum melakukan re-dispatch pada fase recovery.
     */
    private function releaseSyncJobUniqueLock(SyncClinicalMeasurementsJob $job): void
    {
        try {
            (new UniqueLock(app(CacheRepository::class)))->release($job);
        } catch (Throwable) {
            // Abaikan kegagalan pelepasan cache lock agar tidak menutupi alur rekonsiliasi utama
        }
    }

    /**
     * Hitung idempotency key deterministik untuk revisi berikutnya dari sebuah HealthRecord.
     */
    public function nextRevisionIdempotencyKey(int $healthRecordId): string
    {
        $existingCount = ClinicalRecordSync::query()
            ->where('health_record_id', $healthRecordId)
            ->pluck('id')
            ->count();

        return 'health-record-'.$healthRecordId.'-rev-'.($existingCount + 1);
    }

    /**
     * Validasi prasyarat konfigurasi UUID Concept, Encounter Type, Location, dan Provider/Role sesuai jenis pengukuran.
     * Tidak pernah membuat UUID palsu dan tidak pernah menganggap pasien sebagai Provider klinis.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     encounter_type_uuid: string,
     *     location_uuid: string,
     *     provider_uuid: string|null,
     *     encounter_role_uuid: string|null,
     *     height_concept_uuid: string|null,
     *     weight_concept_uuid: string|null,
     *     bmi_concept_uuid: string|null,
     *     systolic_concept_uuid: string|null,
     *     diastolic_concept_uuid: string|null
     * }
     */
    public function validatePrerequisitesForPayload(
        array $payload,
        ?string $patientUuid = null,
        ?string $personUuid = null,
    ): array {
        $enabled = (bool) config('services.openmrs.vital_signs.enabled', false);
        if (! $enabled) {
            throw new RuntimeException(self::ERROR_NOT_ENABLED);
        }

        $encounterTypeUuid = trim((string) config('services.openmrs.vital_signs.encounter_type_uuid', ''));
        if (! $this->isValidUuid($encounterTypeUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        $locationRaw = config('services.openmrs.vital_signs.location_uuid');
        $locationUuid = is_string($locationRaw) && trim($locationRaw) !== '' ? trim($locationRaw) : '';
        if (! $this->isValidUuid($locationUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        $requireProvider = (bool) config('services.openmrs.vital_signs.require_provider', false);
        $providerRaw = config('services.openmrs.vital_signs.provider_uuid');
        $roleRaw = config('services.openmrs.vital_signs.encounter_role_uuid');
        $providerUuid = is_string($providerRaw) && trim($providerRaw) !== '' ? trim($providerRaw) : null;
        $encounterRoleUuid = is_string($roleRaw) && trim($roleRaw) !== '' ? trim($roleRaw) : null;

        if ($requireProvider || $providerUuid !== null || $encounterRoleUuid !== null) {
            if ($providerUuid === null || $encounterRoleUuid === null
                || ! $this->isValidUuid($providerUuid)
                || ! $this->isValidUuid($encounterRoleUuid)) {
                throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
            }
            $providerUuid = strtolower($providerUuid);
            $encounterRoleUuid = strtolower($encounterRoleUuid);

            // Jangan pernah menganggap Patient UUID atau Person UUID pasien sebagai Provider,
            // dan pastikan Provider UUID tidak sama dengan Encounter Role UUID.
            $normalizedPatientUuid = is_string($patientUuid) && trim($patientUuid) !== '' ? strtolower(trim($patientUuid)) : null;
            $normalizedPersonUuid = is_string($personUuid) && trim($personUuid) !== '' ? strtolower(trim($personUuid)) : null;

            if ($providerUuid === $encounterRoleUuid
                || ($normalizedPatientUuid !== null && $providerUuid === $normalizedPatientUuid)
                || ($normalizedPersonUuid !== null && $providerUuid === $normalizedPersonUuid)) {
                throw new RuntimeException(self::ERROR_PROVIDER_INVALID);
            }
        }

        $hasHeight = isset($payload['height']) && $payload['height'] !== null;
        $hasWeight = isset($payload['weight']) && $payload['weight'] !== null;
        $hasSystolic = isset($payload['systolic']) && $payload['systolic'] !== null;
        $hasDiastolic = isset($payload['diastolic']) && $payload['diastolic'] !== null;

        if (($hasHeight xor $hasWeight) || ($hasSystolic xor $hasDiastolic)) {
            throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
        }

        if (! ($hasHeight && $hasWeight) && ! ($hasSystolic && $hasDiastolic)) {
            throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
        }

        $heightUuid = null;
        $weightUuid = null;
        $bmiUuid = null;

        if ($hasHeight && $hasWeight) {
            if (! is_numeric($payload['height']) || ! is_numeric($payload['weight'])) {
                throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
            }

            $hVal = (float) $payload['height'];
            $wVal = (float) $payload['weight'];
            if ($hVal < 50 || $hVal > 250 || $wVal < 10 || $wVal > 300) {
                throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
            }

            $heightUuid = trim((string) config('services.openmrs.vital_signs.height_concept_uuid', ''));
            $weightUuid = trim((string) config('services.openmrs.vital_signs.weight_concept_uuid', ''));

            if (! $this->isValidUuid($heightUuid) || ! $this->isValidUuid($weightUuid)) {
                throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
            }

            $bmiRaw = config('services.openmrs.vital_signs.bmi_concept_uuid');
            if (is_string($bmiRaw) && trim($bmiRaw) !== '') {
                $bmiCandidate = trim($bmiRaw);
                if (! $this->isValidUuid($bmiCandidate)) {
                    throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
                }
                $bmiUuid = strtolower($bmiCandidate);
            }

            $heightUuid = strtolower($heightUuid);
            $weightUuid = strtolower($weightUuid);
        }

        $systolicUuid = null;
        $diastolicUuid = null;

        if ($hasSystolic && $hasDiastolic) {
            if (! is_numeric($payload['systolic']) || ! is_numeric($payload['diastolic'])) {
                throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
            }

            $sVal = (int) $payload['systolic'];
            $dVal = (int) $payload['diastolic'];
            if ($sVal < 70 || $sVal > 250 || $dVal < 40 || $dVal > 150) {
                throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
            }

            $systolicUuid = trim((string) config('services.openmrs.vital_signs.systolic_concept_uuid', ''));
            $diastolicUuid = trim((string) config('services.openmrs.vital_signs.diastolic_concept_uuid', ''));

            if (! $this->isValidUuid($systolicUuid) || ! $this->isValidUuid($diastolicUuid)) {
                throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
            }

            $systolicUuid = strtolower($systolicUuid);
            $diastolicUuid = strtolower($diastolicUuid);
        }

        return [
            'encounter_type_uuid' => strtolower($encounterTypeUuid),
            'location_uuid' => strtolower($locationUuid),
            'provider_uuid' => $providerUuid,
            'encounter_role_uuid' => $encounterRoleUuid,
            'height_concept_uuid' => $heightUuid,
            'weight_concept_uuid' => $weightUuid,
            'bmi_concept_uuid' => $bmiUuid,
            'systolic_concept_uuid' => $systolicUuid,
            'diastolic_concept_uuid' => $diastolicUuid,
        ];
    }

    /**
     * Bangun payload POST `/ws/rest/v1/encounter` yang mengelompokkan seluruh Observation
     * dalam satu sesi pemeriksaan di bawah satu Encounter.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function buildEncounterPayload(string $patientUuid, array $payload, ?string $personUuid = null): array
    {
        $patientUuid = strtolower(trim($patientUuid));
        if (! $this->isValidUuid($patientUuid)) {
            throw new RuntimeException(self::ERROR_PATIENT_UNLINKED);
        }

        $prereqs = $this->validatePrerequisitesForPayload($payload, $patientUuid, $personUuid);

        $recordedAt = isset($payload['recorded_at']) && is_string($payload['recorded_at']) && $payload['recorded_at'] !== ''
            ? Carbon::parse($payload['recorded_at'], 'Asia/Jakarta')
            : now('Asia/Jakarta');

        $obsDatetime = $recordedAt->format('Y-m-d\TH:i:s.000O');

        $obs = [];

        if ($prereqs['height_concept_uuid'] !== null && isset($payload['height'])) {
            $obs[] = [
                'person' => $patientUuid,
                'obsDatetime' => $obsDatetime,
                'concept' => $prereqs['height_concept_uuid'],
                'value' => round((float) $payload['height'], 2),
            ];
        }

        if ($prereqs['weight_concept_uuid'] !== null && isset($payload['weight'])) {
            $obs[] = [
                'person' => $patientUuid,
                'obsDatetime' => $obsDatetime,
                'concept' => $prereqs['weight_concept_uuid'],
                'value' => round((float) $payload['weight'], 2),
            ];
        }

        if ($prereqs['bmi_concept_uuid'] !== null && isset($payload['height'], $payload['weight'])) {
            $heightM = (float) $payload['height'] / 100;
            $bmiValue = $heightM > 0 ? round((float) $payload['weight'] / ($heightM * $heightM), 2) : null;
            if ($bmiValue !== null) {
                $obs[] = [
                    'person' => $patientUuid,
                    'obsDatetime' => $obsDatetime,
                    'concept' => $prereqs['bmi_concept_uuid'],
                    'value' => $bmiValue,
                ];
            }
        }

        if ($prereqs['systolic_concept_uuid'] !== null && isset($payload['systolic'])) {
            $obs[] = [
                'person' => $patientUuid,
                'obsDatetime' => $obsDatetime,
                'concept' => $prereqs['systolic_concept_uuid'],
                'value' => (int) $payload['systolic'],
            ];
        }

        if ($prereqs['diastolic_concept_uuid'] !== null && isset($payload['diastolic'])) {
            $obs[] = [
                'person' => $patientUuid,
                'obsDatetime' => $obsDatetime,
                'concept' => $prereqs['diastolic_concept_uuid'],
                'value' => (int) $payload['diastolic'],
            ];
        }

        $encounterPayload = [
            'patient' => $patientUuid,
            'encounterDatetime' => $obsDatetime,
            'encounterType' => $prereqs['encounter_type_uuid'],
            'location' => $prereqs['location_uuid'],
            'obs' => $obs,
        ];

        if ($prereqs['provider_uuid'] !== null && $prereqs['encounter_role_uuid'] !== null) {
            $encounterPayload['encounterProviders'] = [
                [
                    'provider' => $prereqs['provider_uuid'],
                    'encounterRole' => $prereqs['encounter_role_uuid'],
                ],
            ];
        }

        return $encounterPayload;
    }

    /**
     * Kirim POST `/ws/rest/v1/encounter` ke OpenMRS dan kembalikan `encounter_uuid` beserta `observation_uuids`.
     * Hanya berhasil apabila `encounter_uuid` DAN seluruh `observation_uuids` wajib terkonfirmasi di response.
     *
     * @param  array<string, mixed>  $payload
     * @return array{encounter_uuid: string, observation_uuids: array<string, string>}
     */
    public function createVitalSignsEncounter(
        OpenmrsConfig $config,
        string $patientUuid,
        array $payload,
        ?string $personUuid = null,
    ): array {
        $prereqs = $this->validatePrerequisitesForPayload($payload, $patientUuid, $personUuid);
        $encounterPayload = $this->buildEncounterPayload($patientUuid, $payload, $personUuid);

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->post('/ws/rest/v1/encounter', $encounterPayload);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $encounterUuid = $json['uuid'] ?? null;
        if (! is_string($encounterUuid) || ! $this->isValidUuid($encounterUuid)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $obsUuids = $this->extractObservationUuids($json['obs'] ?? [], $prereqs);
        if (! $this->hasAllExpectedObservationUuids($obsUuids, $prereqs, $payload)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        return [
            'encounter_uuid' => strtolower($encounterUuid),
            'observation_uuids' => $obsUuids,
        ];
    }

    /**
     * Rekonsiliasi GET ke OpenMRS untuk memeriksa apakah Encounter aktif (non-voided) untuk sesi pengukuran yang sama
     * sudah pernah terbuat (mencegah duplikasi Encounter/Observation saat timeout atau retry).
     *
     * @param  array<string, mixed>  $payload
     * @return array{encounter_uuid: string, observation_uuids: array<string, string>}|null
     */
    public function findMatchingEncounter(OpenmrsConfig $config, string $patientUuid, array $payload): ?array
    {
        $patientUuid = strtolower(trim($patientUuid));
        if (! $this->isValidUuid($patientUuid)) {
            return null;
        }

        $prereqs = $this->validatePrerequisitesForPayload($payload, $patientUuid);
        $targetDate = isset($payload['recorded_at']) && is_string($payload['recorded_at'])
            ? Carbon::parse($payload['recorded_at'], 'Asia/Jakarta')->format('Y-m-d\TH:i:s')
            : null;

        if ($targetDate === null) {
            return null;
        }

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->get('/ws/rest/v1/encounter', [
                'patient' => $patientUuid,
                'v' => 'full',
                'limit' => 10,
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json) || ! is_array($json['results'] ?? null)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        foreach ($json['results'] as $encounter) {
            if (! is_array($encounter) || ($encounter['voided'] ?? false) === true) {
                continue;
            }

            $uuid = $encounter['uuid'] ?? null;
            if (! is_string($uuid) || ! $this->isValidUuid($uuid)) {
                continue;
            }

            $encDateRaw = (string) ($encounter['encounterDatetime'] ?? '');
            if ($encDateRaw === '') {
                continue;
            }

            $encDate = Carbon::parse($encDateRaw)->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i:s');
            if ($encDate !== $targetDate) {
                continue;
            }

            $obsUuids = $this->extractObservationUuids($encounter['obs'] ?? [], $prereqs);
            if ($this->hasAllExpectedObservationUuids($obsUuids, $prereqs, $payload)
                && $this->matchesExpectedMeasurements($encounter['obs'] ?? [], $prereqs, $payload)) {
                return [
                    'encounter_uuid' => strtolower($uuid),
                    'observation_uuids' => $obsUuids,
                ];
            }
        }

        return null;
    }

    /**
     * Void (soft-delete dengan audit trail dan alasan wajib, tanpa purge permanen) sebuah Encounter di OpenMRS
     * ketika pengguna menghapus/mengoreksi pencatatan pengukuran yang salah.
     */
    public function voidEncounter(
        OpenmrsConfig $config,
        string $encounterUuid,
        string $reason = self::DEFAULT_VOID_REASON_DELETE,
    ): void {
        if (! (bool) config('services.openmrs.vital_signs.enabled', false)) {
            throw new RuntimeException(self::ERROR_NOT_ENABLED);
        }

        $encounterUuid = strtolower(trim($encounterUuid));
        if (! $this->isValidUuid($encounterUuid)) {
            return;
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
        }

        $request = $this->openMrs->pendingRequest($config);
        $url = '/ws/rest/v1/encounter/'.$encounterUuid.'?'.http_build_query(['reason' => $trimmedReason]);

        try {
            $response = $request->delete($url);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || (! $response->successful() && $response->status() !== 404)) {
            throw new RuntimeException('http_'.$response->status());
        }
    }

    /**
     * Periksa status sebuah Encounter di OpenMRS secara GET-only (`voided` vs `active`).
     *
     * @return 'voided'|'active'
     */
    public function checkEncounterVoidStatus(OpenmrsConfig $config, string $encounterUuid): string
    {
        $encounterUuid = strtolower(trim($encounterUuid));
        if (! $this->isValidUuid($encounterUuid)) {
            throw new RuntimeException(self::ERROR_PAYLOAD_INVALID);
        }

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->get('/ws/rest/v1/encounter/'.$encounterUuid, [
                'v' => 'custom:(uuid,voided)',
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->status() === 404) {
            return 'voided';
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json) || ! array_key_exists('voided', $json)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        return ($json['voided'] ?? false) === true ? 'voided' : 'active';
    }

    /**
     * Wrapper aman `checkEncounterVoidStatus` yang mengembalikan `'unknown'` jika request GET gagal.
     *
     * @return 'voided'|'active'|'unknown'
     */
    public function tryCheckEncounterVoidStatus(OpenmrsConfig $config, string $encounterUuid): string
    {
        try {
            return $this->checkEncounterVoidStatus($config, $encounterUuid);
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Verifikasi READ-ONLY (GET) terhadap kesiapan Encounter Provider & Role pada server OpenMRS target:
     * - `GET /ws/rest/v1/session`: apakah akun integrasi terautentikasi dan memiliki `currentProvider` bawaan
     * - `GET /ws/rest/v1/encounterrole`: daftar Encounter Role aktif yang tersedia di server
     * - `GET /ws/rest/v1/provider/{uuid}` (bila dikonfigurasi): validasi Provider UUID non-retired
     * Tidak pernah mencetak atau menyimpan data PHI person maupun daftar user/klinisi secara massal.
     *
     * @return array{
     *     session_checked: bool,
     *     integration_account_has_provider: bool,
     *     roles_accessible: bool,
     *     role_count: int,
     *     configured_role_valid: bool,
     *     configured_provider_valid: bool,
     *     error: string|null
     * }
     */
    public function verifyEncounterProviderMetadata(OpenmrsConfig $config): array
    {
        $request = $this->openMrs->pendingRequest($config);
        $roleRaw = config('services.openmrs.vital_signs.encounter_role_uuid');
        $providerRaw = config('services.openmrs.vital_signs.provider_uuid');
        $roleUuid = is_string($roleRaw) && trim($roleRaw) !== '' ? strtolower(trim($roleRaw)) : null;
        $providerUuid = is_string($providerRaw) && trim($providerRaw) !== '' ? strtolower(trim($providerRaw)) : null;

        $sessionChecked = false;
        $accountHasProvider = false;
        try {
            $sessionResp = $request->get('/ws/rest/v1/session');
            if (! $sessionResp->redirect() && $sessionResp->successful()) {
                $sessionJson = $sessionResp->json();
                if (is_array($sessionJson)) {
                    $sessionChecked = ($sessionJson['authenticated'] ?? false) === true;
                    $accountHasProvider = isset($sessionJson['currentProvider']['uuid'])
                        && is_string($sessionJson['currentProvider']['uuid'])
                        && $this->isValidUuid($sessionJson['currentProvider']['uuid']);
                }
            }
        } catch (ConnectionException) {
            $sessionChecked = false;
        }

        try {
            $roleResp = $request->get('/ws/rest/v1/encounterrole', [
                'v' => 'custom:(uuid,display,retired)',
                'limit' => 50,
            ]);
        } catch (ConnectionException) {
            return [
                'session_checked' => $sessionChecked,
                'integration_account_has_provider' => $accountHasProvider,
                'roles_accessible' => false,
                'role_count' => 0,
                'configured_role_valid' => false,
                'configured_provider_valid' => false,
                'error' => self::ERROR_CONNECTION_FAILED,
            ];
        }

        if ($roleResp->redirect() || ! $roleResp->successful()) {
            return [
                'session_checked' => $sessionChecked,
                'integration_account_has_provider' => $accountHasProvider,
                'roles_accessible' => false,
                'role_count' => 0,
                'configured_role_valid' => false,
                'configured_provider_valid' => false,
                'error' => 'http_'.$roleResp->status(),
            ];
        }

        $roleJson = $roleResp->json();
        $roles = is_array($roleJson['results'] ?? null) ? $roleJson['results'] : [];
        $configuredRoleValid = false;

        if ($roleUuid !== null && $this->isValidUuid($roleUuid)) {
            foreach ($roles as $role) {
                if (is_array($role)
                    && strtolower((string) ($role['uuid'] ?? '')) === $roleUuid
                    && ($role['retired'] ?? false) !== true) {
                    $configuredRoleValid = true;
                    break;
                }
            }
        }

        $configuredProviderValid = false;
        if ($providerUuid !== null && $this->isValidUuid($providerUuid)) {
            try {
                $provResp = $request->get('/ws/rest/v1/provider/'.$providerUuid, [
                    'v' => 'custom:(uuid,identifier,retired)',
                ]);
                if (! $provResp->redirect() && $provResp->successful()) {
                    $provJson = $provResp->json();
                    $configuredProviderValid = is_array($provJson)
                        && strtolower((string) ($provJson['uuid'] ?? '')) === $providerUuid
                        && ($provJson['retired'] ?? false) !== true;
                }
            } catch (ConnectionException) {
                $configuredProviderValid = false;
            }
        }

        return [
            'session_checked' => $sessionChecked,
            'integration_account_has_provider' => $accountHasProvider,
            'roles_accessible' => true,
            'role_count' => count($roles),
            'configured_role_valid' => $configuredRoleValid,
            'configured_provider_valid' => $configuredProviderValid,
            'error' => null,
        ];
    }

    /**
     * Tahap 1 Transaksi Terdistribusi (Pre-Void Intent Commit):
     * Kunci baris outbox (`SELECT ... FOR UPDATE`) lalu simpan niat void beserta target perubahan lokal
     * dan UUID Encounter lama ke PostgreSQL SEBELUM memanggil DELETE ke OpenMRS.
     *
     * Jika aplikasi crash atau request timeout setelah OpenMRS melakukan void, sistem tidak pernah
     * mengklaim data lama masih aktif (`synced`), melainkan berada pada status `needs_reconciliation`
     * dengan jejak UUID Encounter lama yang utuh.
     *
     * @param  'update'|'delete'  $operation
     * @param  array<string, mixed>|null  $targetAttributes
     */
    public function beginDistributedVoidIntent(
        ClinicalRecordSync $sync,
        string $operation,
        string $voidReason,
        ?array $targetAttributes = null,
        ?string $revisionIdempotencyKey = null,
    ): ClinicalRecordSync {
        return DB::transaction(function () use ($sync, $operation, $voidReason, $targetAttributes, $revisionIdempotencyKey): ClinicalRecordSync {
            $locked = ClinicalRecordSync::query()
                ->whereKey($sync->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($locked->sync_status, [
                ClinicalRecordSync::StatusProcessing,
                ClinicalRecordSync::StatusNeedsReconciliation,
            ], true)) {
                throw new RuntimeException('sync_conflict');
            }

            $payload = is_array($locked->payload) ? $locked->payload : [];
            $payload['_reconciliation'] = [
                'operation' => $operation,
                'void_reason' => $voidReason,
                'previous_encounter_uuid' => $locked->encounter_uuid,
                'remote_void_confirmed' => false,
                'local_mutation_applied' => false,
                'target_attributes' => $targetAttributes,
                'revision_idempotency_key' => $revisionIdempotencyKey,
                'started_at' => now()->toIso8601String(),
            ];

            $locked->forceFill([
                'payload' => $payload,
                'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                'last_error_code' => 'void_in_progress',
                'last_attempt_at' => now(),
            ])->save();

            return $locked;
        });
    }

    /**
     * Tandai baris outbox yang sudah `synced` sebagai void tertunda (`needs_reconciliation` dengan
     * `last_error_code = 'vital_signs_not_enabled'` dan `local_mutation_applied = true`) ketika
     * `OPENMRS_VITAL_SIGNS_SYNC_ENABLED=false`, tanpa memanggil DELETE ke OpenMRS.
     *
     * @param  'update'|'delete'  $operation
     * @param  array<string, mixed>|null  $targetAttributes
     */
    public function markVoidDeferredWhileDisabled(
        ClinicalRecordSync $sync,
        string $operation,
        string $voidReason,
        ?array $targetAttributes = null,
        ?string $revisionIdempotencyKey = null,
    ): ClinicalRecordSync {
        $payload = is_array($sync->payload) ? $sync->payload : [];
        $payload['_reconciliation'] = [
            'operation' => $operation,
            'void_reason' => $voidReason,
            'previous_encounter_uuid' => $sync->encounter_uuid,
            'remote_void_confirmed' => false,
            'local_mutation_applied' => true,
            'target_attributes' => $targetAttributes,
            'revision_idempotency_key' => $revisionIdempotencyKey,
            'started_at' => now()->toIso8601String(),
        ];

        $sync->forceFill([
            'payload' => $payload,
            'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
            'last_error_code' => self::ERROR_NOT_ENABLED,
            'last_attempt_at' => now(),
        ])->save();

        return $sync;
    }

    /**
     * Tahap 2 Transaksi Terdistribusi (Remote Void Confirmed):
     * Catat bahwa OpenMRS telah mengonfirmasi void Encounter lama sebelum mutasi database lokal dijalankan.
     * Apabila commit lokal gagal setelah titik ini, status tetap `needs_reconciliation` dengan
     * `remote_void_confirmed = true` dan `last_error_code = 'void_confirmed_local_pending'`.
     */
    public function markRemoteVoidConfirmed(ClinicalRecordSync $sync): ClinicalRecordSync
    {
        $payload = is_array($sync->payload) ? $sync->payload : [];
        if (is_array($payload['_reconciliation'] ?? null)) {
            $payload['_reconciliation']['remote_void_confirmed'] = true;
            $payload['_reconciliation']['remote_voided_at'] = now()->toIso8601String();
        }

        $sync->forceFill([
            'payload' => $payload,
            'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
            'last_error_code' => 'void_confirmed_local_pending',
        ])->save();

        return $sync;
    }

    /**
     * Kembalikan status ke `synced` HANYA jika dipastikan Encounter di OpenMRS belum di-void
     * (misalnya gagal validasi konfigurasi sebelum request dikirim, HTTP 401/403, atau hasil GET `voided === false`).
     */
    public function revertVoidIntentWhenRemoteStillActive(ClinicalRecordSync $sync): ClinicalRecordSync
    {
        $payload = is_array($sync->payload) ? $sync->payload : [];
        unset($payload['_reconciliation']);

        $sync->forceFill([
            'payload' => $payload,
            'sync_status' => ClinicalRecordSync::StatusSynced,
            'last_error_code' => null,
        ])->save();

        return $sync;
    }

    /**
     * Mekanisme Recovery & Rekonsiliasi deterministik berbasis GET untuk record `clinical_record_syncs`
     * yang berada pada status `needs_reconciliation` atau `processing` yang tertinggal (stale).
     *
     * - Tidak pernah langsung mengirim POST ulang tanpa memeriksa kondisi remote via GET.
     * - Menangani pemulihan setelah crash di antara void & update lokal, kegagalan transaksi PostgreSQL
     *   setelah void, timeout saat void, maupun kegagalan dispatch job revisi baru.
     *
     * @return 'reconciled_voided'|'reconciled_updated'|'reconciled_synced'|'requeued_pending'|'reconciliation_failed'|'skipped'
     */
    public function reconcileClinicalRecordSync(
        int $syncId,
        OpenmrsConfig $config,
        bool $dispatchIfAbsent = false,
    ): string {
        if (! (bool) config('services.openmrs.vital_signs.enabled', false)) {
            return 'skipped';
        }

        $sync = ClinicalRecordSync::query()->find($syncId);
        if ($sync === null) {
            return 'skipped';
        }

        if (! in_array($sync->sync_status, [
            ClinicalRecordSync::StatusNeedsReconciliation,
            ClinicalRecordSync::StatusProcessing,
        ], true)) {
            return 'skipped';
        }

        $payload = is_array($sync->payload) ? $sync->payload : [];
        $reconciliation = is_array($payload['_reconciliation'] ?? null) ? $payload['_reconciliation'] : null;

        // KASUS 1: Rekonsiliasi operasi Update / Delete terdistribusi pada Encounter yang sudah pernah ada
        if (is_string($sync->encounter_uuid) && $sync->encounter_uuid !== '' && $reconciliation !== null) {
            $operation = (string) ($reconciliation['operation'] ?? '');
            $voidReason = (string) ($reconciliation['void_reason'] ?? self::DEFAULT_VOID_REASON_DELETE);
            $remoteVoidConfirmed = (bool) ($reconciliation['remote_void_confirmed'] ?? false);

            if (! $remoteVoidConfirmed) {
                $voidStatus = $this->tryCheckEncounterVoidStatus($config, $sync->encounter_uuid);
                if ($voidStatus === 'unknown') {
                    return 'reconciliation_failed';
                }

                if ($voidStatus === 'active') {
                    try {
                        $this->voidEncounter($config, $sync->encounter_uuid, $voidReason);
                    } catch (Throwable) {
                        return 'reconciliation_failed';
                    }
                }
            }

            if ($operation === 'delete') {
                DB::transaction(function () use ($sync, $payload): void {
                    if ($sync->health_record_id !== null) {
                        HealthRecord::query()->whereKey($sync->health_record_id)->delete();
                    }

                    $updatedPayload = $payload;
                    $updatedPayload['_reconciliation']['remote_void_confirmed'] = true;
                    $updatedPayload['_reconciliation']['local_mutation_applied'] = true;

                    $sync->forceFill([
                        'payload' => $updatedPayload,
                        'sync_status' => ClinicalRecordSync::StatusVoided,
                        'last_error_code' => null,
                    ])->save();
                });

                return 'reconciled_voided';
            }

            if ($operation === 'update') {
                $targetAttributes = is_array($reconciliation['target_attributes'] ?? null)
                    ? $reconciliation['target_attributes']
                    : [];
                $revKey = is_string($reconciliation['revision_idempotency_key'] ?? null) && $reconciliation['revision_idempotency_key'] !== ''
                    ? $reconciliation['revision_idempotency_key']
                    : 'health-record-'.$sync->health_record_id.'-rev-reconciled';

                /** @var ClinicalRecordSync|null $revisionSync */
                $revisionSync = DB::transaction(function () use ($sync, $payload, $targetAttributes, $revKey): ?ClinicalRecordSync {
                    $healthRecord = $sync->health_record_id !== null
                        ? HealthRecord::query()->whereKey($sync->health_record_id)->lockForUpdate()->first()
                        : null;

                    $localAlreadyApplied = (bool) ($payload['_reconciliation']['local_mutation_applied'] ?? false);

                    if (! $localAlreadyApplied && $healthRecord !== null && $targetAttributes !== []) {
                        $healthRecord->update($targetAttributes);
                        $healthRecord = $healthRecord->fresh();
                    }

                    $updatedPayload = $payload;
                    $updatedPayload['_reconciliation']['remote_void_confirmed'] = true;
                    $updatedPayload['_reconciliation']['local_mutation_applied'] = true;

                    $sync->forceFill([
                        'payload' => $updatedPayload,
                        'sync_status' => ClinicalRecordSync::StatusVoided,
                        'last_error_code' => null,
                    ])->save();

                    $existingRevision = ClinicalRecordSync::query()
                        ->where('idempotency_key', $revKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existingRevision !== null) {
                        return $existingRevision;
                    }

                    if ($healthRecord === null) {
                        return null;
                    }

                    $built = $this->buildOutboxRecordData($healthRecord);

                    return ClinicalRecordSync::query()->create([
                        'user_id' => $sync->user_id,
                        'health_record_id' => $healthRecord->health_record_id,
                        'patient_uuid' => $sync->patient_uuid,
                        'record_type' => $built['record_type'],
                        'payload' => $built['payload'],
                        'idempotency_key' => $revKey,
                        'sync_status' => ClinicalRecordSync::StatusPending,
                        'attempt_count' => 0,
                    ]);
                });

                // Periksa kondisi remote via GET untuk revisi baru agar tidak membuat Encounter duplikat
                if ($revisionSync !== null && $revisionSync->sync_status !== ClinicalRecordSync::StatusSynced && is_string($revisionSync->patient_uuid) && $revisionSync->patient_uuid !== '') {
                    try {
                        $matching = $this->findMatchingEncounter(
                            $config,
                            $revisionSync->patient_uuid,
                            is_array($revisionSync->payload) ? $revisionSync->payload : [],
                        );
                        if ($matching !== null) {
                            $revisionSync->forceFill([
                                'encounter_uuid' => $matching['encounter_uuid'],
                                'observation_uuids' => $matching['observation_uuids'],
                                'sync_status' => ClinicalRecordSync::StatusSynced,
                                'synced_at' => now(),
                                'last_error_code' => null,
                            ])->save();
                        } elseif ($dispatchIfAbsent) {
                            $job = new SyncClinicalMeasurementsJob((int) $revisionSync->id);
                            $this->releaseSyncJobUniqueLock($job);
                            $queueName = (string) config('services.openmrs.vital_signs.queue', 'default');
                            dispatch($job->onQueue($queueName)->afterCommit());
                        }
                    } catch (Throwable) {
                        // Biarkan revisi tetap pada status pending/needs_reconciliation tanpa duplikasi POST
                    }
                }

                return 'reconciled_updated';
            }
        }

        // KASUS 2: Rekonsiliasi pembuatan Encounter baru / revisi yang tertahan (belum memiliki encounter_uuid)
        $patientUuid = is_string($sync->patient_uuid) ? trim($sync->patient_uuid) : '';
        if ($patientUuid === '') {
            $link = OpenmrsPatientLink::query()->where('user_id', $sync->user_id)->first();
            $patientUuid = ($link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid))
                ? trim($link->patient_uuid)
                : '';
        }

        if ($patientUuid === '') {
            return 'reconciliation_failed';
        }

        try {
            $matching = $this->findMatchingEncounter($config, $patientUuid, $payload);
        } catch (Throwable) {
            return 'reconciliation_failed';
        }

        if ($matching !== null) {
            $sync->forceFill([
                'patient_uuid' => $patientUuid,
                'encounter_uuid' => $matching['encounter_uuid'],
                'observation_uuids' => $matching['observation_uuids'],
                'sync_status' => ClinicalRecordSync::StatusSynced,
                'synced_at' => now(),
                'last_error_code' => null,
            ])->save();

            return 'reconciled_synced';
        }

        $sync->forceFill([
            'patient_uuid' => $patientUuid,
            'sync_status' => ClinicalRecordSync::StatusPending,
            'last_error_code' => null,
        ])->save();

        if ($dispatchIfAbsent) {
            $job = new SyncClinicalMeasurementsJob((int) $sync->id);
            $this->releaseSyncJobUniqueLock($job);

            try {
                $queueName = (string) config('services.openmrs.vital_signs.queue', 'default');
                dispatch($job->onQueue($queueName)->afterCommit());
            } catch (Throwable) {
                $this->releaseSyncJobUniqueLock($job);
                $sync->forceFill([
                    'sync_status' => ClinicalRecordSync::StatusNeedsReconciliation,
                    'last_error_code' => 'queue_dispatch_failed',
                ])->save();

                return 'reconciliation_failed';
            }
        }

        return 'requeued_pending';
    }

    /**
     * Ambil riwayat pengukuran tinggi, berat, BMI, dan tekanan darah dari Encounter OpenMRS,
     * dengan perhitungan BMI yang hanya memasangkan tinggi dan berat dari sesi Encounter yang sama.
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     bmi_trend: list<array<string, mixed>>,
     *     blood_pressure_trend: list<array<string, mixed>>,
     *     has_more: bool
     * }
     */
    public function getClinicalVitalSignsHistory(
        OpenmrsConfig $config,
        string $patientUuid,
        int $page = 1,
        int $perPage = 15,
    ): array {
        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->get('/ws/rest/v1/encounter', [
                'patient' => $patientUuid,
                'v' => 'full',
                'startIndex' => ($page - 1) * $perPage,
                'limit' => $perPage,
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json) || ! is_array($json['results'] ?? null)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $heightConceptUuid = strtolower(trim((string) config('services.openmrs.vital_signs.height_concept_uuid', '')));
        $weightConceptUuid = strtolower(trim((string) config('services.openmrs.vital_signs.weight_concept_uuid', '')));
        $systolicConceptUuid = strtolower(trim((string) config('services.openmrs.vital_signs.systolic_concept_uuid', '')));
        $diastolicConceptUuid = strtolower(trim((string) config('services.openmrs.vital_signs.diastolic_concept_uuid', '')));

        $items = [];
        $bmiTrend = [];
        $bpTrend = [];

        foreach ($json['results'] as $encounter) {
            if (! is_array($encounter)) {
                continue;
            }

            $height = null;
            $weight = null;
            $systolic = null;
            $diastolic = null;

            $obsList = is_array($encounter['obs'] ?? null) ? $encounter['obs'] : [];
            foreach ($obsList as $ob) {
                if (! is_array($ob) || ($ob['voided'] ?? false) === true) {
                    continue;
                }

                $conceptUuid = strtolower(trim((string) ($ob['concept']['uuid'] ?? '')));
                $val = $ob['value'] ?? null;

                if (! is_numeric($val)) {
                    continue;
                }

                if ($heightConceptUuid !== '' && $conceptUuid === $heightConceptUuid) {
                    $height = round((float) $val, 2);
                } elseif ($weightConceptUuid !== '' && $conceptUuid === $weightConceptUuid) {
                    $weight = round((float) $val, 2);
                } elseif ($systolicConceptUuid !== '' && $conceptUuid === $systolicConceptUuid) {
                    $systolic = (int) $val;
                } elseif ($diastolicConceptUuid !== '' && $conceptUuid === $diastolicConceptUuid) {
                    $diastolic = (int) $val;
                }
            }

            // Hanya sertakan encounter yang memiliki setidaknya pasangan BMI atau pasangan Tekanan Darah
            $hasPairedBmi = $height !== null && $weight !== null;
            $hasPairedBp = $systolic !== null && $diastolic !== null;

            if (! $hasPairedBmi && ! $hasPairedBp && $height === null && $weight === null && $systolic === null && $diastolic === null) {
                continue;
            }

            // Penting: BMI hanya dihitung jika tinggi DAN berat tercatat pada Encounter yang sama
            $calculated = $this->selfAssessment->calculate([
                'height' => $hasPairedBmi ? $height : null,
                'weight' => $hasPairedBmi ? $weight : null,
                'systolic' => $hasPairedBp ? $systolic : null,
                'diastolic' => $hasPairedBp ? $diastolic : null,
            ]);

            $bmiFull = $calculated['_bmi_full_precision'];
            $bmiCategory = $this->selfAssessment->bmiCategory($bmiFull);
            $recordedAt = (string) ($encounter['encounterDatetime'] ?? '');
            $recordedDate = $recordedAt !== '' ? substr($recordedAt, 0, 10) : null;

            $item = [
                'source' => 'openmrs',
                'encounter_uuid' => $encounter['uuid'] ?? null,
                'recorded_at' => $recordedAt ?: null,
                'recorded_date' => $recordedDate,
                'height' => $height,
                'weight' => $weight,
                'bmi' => $calculated['bmi'],
                'bmi_category' => $bmiCategory,
                'systolic' => $systolic,
                'diastolic' => $diastolic,
                'blood_pressure_unit' => $hasPairedBp ? 'mmHg' : null,
                'warning_status' => $calculated['warning_status'],
                'warning_message' => $calculated['warning_message'],
            ];

            $items[] = $item;

            if ($calculated['bmi'] !== null) {
                $bmiTrend[] = [
                    'encounter_uuid' => $encounter['uuid'] ?? null,
                    'recorded_at' => $recordedAt ?: null,
                    'recorded_date' => $recordedDate,
                    'height' => $height,
                    'weight' => $weight,
                    'bmi' => $calculated['bmi'],
                    'bmi_category' => $bmiCategory,
                ];
            }

            if ($hasPairedBp) {
                $bpTrend[] = [
                    'encounter_uuid' => $encounter['uuid'] ?? null,
                    'recorded_at' => $recordedAt ?: null,
                    'recorded_date' => $recordedDate,
                    'systolic' => $systolic,
                    'diastolic' => $diastolic,
                    'unit' => 'mmHg',
                    'warning_status' => $calculated['warning_status'],
                ];
            }
        }

        $links = is_array($json['links'] ?? null) ? $json['links'] : [];

        return [
            'items' => $items,
            'bmi_trend' => $bmiTrend,
            'blood_pressure_trend' => $bpTrend,
            'has_more' => in_array('next', array_column($links, 'rel'), true),
        ];
    }

    public function isDefinitivePreCreationFailure(string $errorCode): bool
    {
        return in_array($errorCode, [
            self::ERROR_NOT_ENABLED,
            self::ERROR_CONFIG_INCOMPLETE,
            self::ERROR_PROVIDER_INVALID,
            self::ERROR_PATIENT_UNLINKED,
            self::ERROR_CONSENT_MISSING,
            self::ERROR_PAYLOAD_INVALID,
            'openmrs_not_configured',
            'OpenMRS integration is not configured.',
            'credential_invalid',
            'endpoint_rejected',
            'http_400',
            'http_401',
            'http_403',
            'http_404',
            'http_422',
        ], true);
    }

    /**
     * Apakah kegagalan saat memanggil voidEncounter() merupakan kegagalan definitif sebelum void dieksekusi oleh OpenMRS.
     */
    public function isDefinitivePreVoidFailure(string $errorCode): bool
    {
        return in_array($errorCode, [
            self::ERROR_PAYLOAD_INVALID,
            'openmrs_not_configured',
            'OpenMRS integration is not configured.',
            'credential_invalid',
            'endpoint_rejected',
            'http_400',
            'http_401',
            'http_403',
        ], true);
    }

    /**
     * @return array{record_type: string, payload: array<string, mixed>}
     */
    public function buildOutboxRecordData(HealthRecord $healthRecord): array
    {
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

        return [
            'record_type' => $recordType,
            'payload' => $payload,
        ];
    }

    /**
     * @param  array<string, string|null>  $prereqs
     * @return array<string, string>
     */
    private function extractObservationUuids(mixed $obsList, array $prereqs): array
    {
        if (! is_array($obsList)) {
            return [];
        }

        $conceptMap = array_filter([
            'height' => $prereqs['height_concept_uuid'] ?? null,
            'weight' => $prereqs['weight_concept_uuid'] ?? null,
            'bmi' => $prereqs['bmi_concept_uuid'] ?? null,
            'systolic' => $prereqs['systolic_concept_uuid'] ?? null,
            'diastolic' => $prereqs['diastolic_concept_uuid'] ?? null,
        ]);

        $reversed = array_flip($conceptMap);
        $uuids = [];

        foreach ($obsList as $ob) {
            if (! is_array($ob)) {
                continue;
            }
            $obUuid = $ob['uuid'] ?? null;
            if (! is_string($obUuid) || ! $this->isValidUuid($obUuid)) {
                continue;
            }

            $conceptUuid = strtolower(trim((string) ($ob['concept']['uuid'] ?? ($ob['concept'] ?? ''))));
            if (isset($reversed[$conceptUuid])) {
                $uuids[$reversed[$conceptUuid]] = strtolower($obUuid);
            } else {
                $uuids[] = strtolower($obUuid);
            }
        }

        return $uuids;
    }

    /**
     * Pastikan seluruh Observation wajib yang dikirim dalam payload telah terkonfirmasi memiliki UUID valid di response OpenMRS.
     *
     * @param  array<string, string>  $obsUuids
     * @param  array<string, string|null>  $prereqs
     * @param  array<string, mixed>  $payload
     */
    private function hasAllExpectedObservationUuids(array $obsUuids, array $prereqs, array $payload): bool
    {
        if ($prereqs['height_concept_uuid'] !== null && isset($payload['height'])) {
            if (! isset($obsUuids['height']) || ! $this->isValidUuid($obsUuids['height'])) {
                return false;
            }
        }

        if ($prereqs['weight_concept_uuid'] !== null && isset($payload['weight'])) {
            if (! isset($obsUuids['weight']) || ! $this->isValidUuid($obsUuids['weight'])) {
                return false;
            }
        }

        if ($prereqs['bmi_concept_uuid'] !== null && isset($payload['height'], $payload['weight'])) {
            if (! isset($obsUuids['bmi']) || ! $this->isValidUuid($obsUuids['bmi'])) {
                return false;
            }
        }

        if ($prereqs['systolic_concept_uuid'] !== null && isset($payload['systolic'])) {
            if (! isset($obsUuids['systolic']) || ! $this->isValidUuid($obsUuids['systolic'])) {
                return false;
            }
        }

        if ($prereqs['diastolic_concept_uuid'] !== null && isset($payload['diastolic'])) {
            if (! isset($obsUuids['diastolic']) || ! $this->isValidUuid($obsUuids['diastolic'])) {
                return false;
            }
        }

        return $obsUuids !== [];
    }

    /**
     * @param  array<string, string|null>  $prereqs
     * @param  array<string, mixed>  $payload
     */
    private function matchesExpectedMeasurements(mixed $obsList, array $prereqs, array $payload): bool
    {
        if (! is_array($obsList) || $obsList === []) {
            return false;
        }

        $observedByConcept = [];
        foreach ($obsList as $ob) {
            if (! is_array($ob)) {
                continue;
            }
            $conceptUuid = strtolower(trim((string) ($ob['concept']['uuid'] ?? ($ob['concept'] ?? ''))));
            if ($conceptUuid !== '' && isset($ob['value']) && is_numeric($ob['value'])) {
                $observedByConcept[$conceptUuid] = (float) $ob['value'];
            }
        }

        if ($prereqs['height_concept_uuid'] !== null && isset($payload['height'])) {
            $expected = round((float) $payload['height'], 2);
            $actual = isset($observedByConcept[$prereqs['height_concept_uuid']])
                ? round($observedByConcept[$prereqs['height_concept_uuid']], 2)
                : null;
            if ($actual !== $expected) {
                return false;
            }
        }

        if ($prereqs['weight_concept_uuid'] !== null && isset($payload['weight'])) {
            $expected = round((float) $payload['weight'], 2);
            $actual = isset($observedByConcept[$prereqs['weight_concept_uuid']])
                ? round($observedByConcept[$prereqs['weight_concept_uuid']], 2)
                : null;
            if ($actual !== $expected) {
                return false;
            }
        }

        if ($prereqs['systolic_concept_uuid'] !== null && isset($payload['systolic'])) {
            $expected = (float) ((int) $payload['systolic']);
            $actual = $observedByConcept[$prereqs['systolic_concept_uuid']] ?? null;
            if ($actual !== $expected) {
                return false;
            }
        }

        if ($prereqs['diastolic_concept_uuid'] !== null && isset($payload['diastolic'])) {
            $expected = (float) ((int) $payload['diastolic']);
            $actual = $observedByConcept[$prereqs['diastolic_concept_uuid']] ?? null;
            if ($actual !== $expected) {
                return false;
            }
        }

        return true;
    }

    private function isValidUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1
            || preg_match('/^[0-9a-f]{32,38}$/i', $value) === 1;
    }
}
