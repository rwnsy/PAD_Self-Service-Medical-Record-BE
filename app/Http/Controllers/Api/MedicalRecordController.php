<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpenmrsPatientLink;
use App\Models\PersonalMedicalRecord;
use App\Models\User;
use App\Services\OpenMrsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class MedicalRecordController extends Controller
{
    public function __construct(private readonly OpenMrsService $openMrs) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));

        try {
            $config = $this->openMrs->getActiveConfig();
        } catch (RuntimeException $e) {
            return $this->failure('Layanan rekam medis klinik belum dikonfigurasi.', 503);
        }

        $link = OpenmrsPatientLink::query()
            ->where('user_id', $user->user_id)
            ->first();

        if ($link !== null && $link->link_source === OpenmrsPatientLink::SourceSelfCreated && $user->openmrs_consent_at === null) {
            return $this->patientNotFound('PATIENT_NOT_FOUND');
        }

        if ($link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid) && $link->patient_uuid !== '') {
            $patientUuid = $link->patient_uuid;
        } else {
            try {
                $patientUuid = $this->openMrs->findPatientUuid($config, $user);
            } catch (Throwable $e) {
                if ($e->getMessage() === OpenMrsService::PATIENT_AMBIGUOUS) {
                    // Jangan memilih salah satu pasien: perlu ditindaklanjuti admin.
                    $this->openMrs->logIntegration($user, 'patient_lookup', 'AMBIGUOUS', OpenMrsService::PATIENT_AMBIGUOUS);

                    return $this->patientNotFound('PATIENT_AMBIGUOUS');
                }

                $this->openMrs->logIntegration($user, 'patient_lookup', 'ERROR', $this->errorTag($e));

                return $this->failure('Gagal terhubung ke layanan rekam medis klinik. Silakan coba beberapa saat lagi.', 503);
            }
        }

        if ($patientUuid === null) {
            // User tidak memiliki NIK atau belum terdaftar di OpenMRS
            return $this->patientNotFound('PATIENT_NOT_FOUND');
        }

        try {
            $result = $this->openMrs->getPatientEncounters($config, $patientUuid, $page, $perPage);
            $this->openMrs->logIntegration($user, 'encounter_fetch', 'SUCCESS');
        } catch (Throwable $e) {
            $this->openMrs->logIntegration($user, 'encounter_fetch', 'ERROR', $this->errorTag($e));

            return $this->failure('Gagal mengambil data rekam medis klinik. Silakan coba beberapa saat lagi.', 503);
        }

        return $this->success('Rekam medis klinik berhasil diambil.', [
            'data' => $result['items'],
            'meta' => [
                'patient_found' => true,
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $result['has_more'],
                'source' => 'openmrs',
            ],
        ]);
    }

    /**
     * Tampilan riwayat kesehatan gabungan (`GET /api/medical-history`) yang menggabungkan:
     * 1. Riwayat klinis dari OpenMRS (`source = openmrs`, `verification = clinical`).
     * 2. Riwayat yang dilaporkan sendiri oleh pengguna (`source = self_reported`, `verification = patient_reported`).
     *
     * Kegagalan OpenMRS pada mode gabungan (`source = all`) tidak menghalangi akses pengguna ke
     * catatan `self_reported` miliknya, melainkan mengembalikan partial response dengan `meta.is_partial = true`
     * dan `meta.source_status.openmrs = 'unavailable'`. Jika klien meminta khusus `source = openmrs` saja
     * dan OpenMRS gagal, endpoint mengembalikan HTTP 503.
     */
    public function combinedHistory(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));
        $sourceFilter = strtolower(trim((string) $request->query('source', 'all')));

        // 1. Ambil seluruh catatan self-reported milik pengguna dari PostgreSQL Laravel
        $selfReportedItems = [];
        $selfReportedSourceStatus = 'skipped';
        if ($sourceFilter === 'all' || $sourceFilter === 'self_reported') {
            $selfReportedSourceStatus = 'available';
            $selfRecords = $user->personalMedicalRecords()
                ->orderByDesc('visit_date')
                ->orderByDesc('personal_medical_record_id')
                ->get();

            foreach ($selfRecords as $record) {
                $selfReportedItems[] = $this->formatSelfReportedHistoryItem($record);
            }
        }

        // 2. Ambil riwayat klinis dari OpenMRS apabila diminta
        $clinicalItems = [];
        $clinicalStatus = 'skipped';
        $openMrsSourceStatus = 'skipped';
        $clinicalError = null;
        $patientFound = false;

        if ($sourceFilter === 'all' || $sourceFilter === 'openmrs') {
            $link = Schema::hasTable('openmrs_patient_links')
                ? OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first()
                : null;

            $consentRevoked = $link !== null
                && $link->link_source === OpenmrsPatientLink::SourceSelfCreated
                && $user->openmrs_consent_at === null;

            $linkedUuid = (! $consentRevoked && $link !== null && $link->status === OpenmrsPatientLink::StatusLinked && is_string($link->patient_uuid) && $link->patient_uuid !== '')
                ? $link->patient_uuid
                : null;

            $hasNik = ! $consentRevoked && is_string($user->nik) && $user->nik !== '';

            if ($linkedUuid === null && ! $hasNik) {
                $clinicalStatus = 'unlinked';
                $openMrsSourceStatus = 'unlinked';
            } else {
                $config = null;
                try {
                    $config = $this->openMrs->getActiveConfig();
                } catch (RuntimeException) {
                    $clinicalStatus = 'unavailable';
                    $openMrsSourceStatus = 'unavailable';
                    $clinicalError = 'OPENMRS_NOT_CONFIGURED';
                }

                if ($config !== null) {
                    $patientUuid = $linkedUuid;
                    if ($patientUuid === null) {
                        try {
                            $patientUuid = $this->openMrs->findPatientUuid($config, $user);
                        } catch (Throwable $e) {
                            if ($e->getMessage() === OpenMrsService::PATIENT_AMBIGUOUS) {
                                $this->openMrs->logIntegration($user, 'patient_lookup', 'AMBIGUOUS', OpenMrsService::PATIENT_AMBIGUOUS);
                                $clinicalStatus = 'patient_ambiguous';
                                $openMrsSourceStatus = 'patient_ambiguous';
                            } else {
                                $errorTag = $this->errorTag($e);
                                $this->openMrs->logIntegration($user, 'patient_lookup', 'ERROR', $errorTag);
                                $clinicalStatus = 'unavailable';
                                $openMrsSourceStatus = 'unavailable';
                                $clinicalError = $errorTag;
                            }
                        }
                    }

                    if ($patientUuid !== null) {
                        $patientFound = true;
                        try {
                            $result = $this->openMrs->getPatientEncounters($config, $patientUuid, 1, 50);
                            $this->openMrs->logIntegration($user, 'encounter_fetch', 'SUCCESS');
                            $clinicalStatus = 'loaded';
                            $openMrsSourceStatus = 'available';

                            foreach ($result['items'] as $encounter) {
                                $clinicalItems[] = $this->formatClinicalHistoryItem($encounter);
                            }
                        } catch (Throwable $e) {
                            $errorTag = $this->errorTag($e);
                            $this->openMrs->logIntegration($user, 'encounter_fetch', 'ERROR', $errorTag);
                            $clinicalStatus = 'unavailable';
                            $openMrsSourceStatus = 'unavailable';
                            $clinicalError = $errorTag;
                        }
                    } elseif (! in_array($clinicalStatus, ['patient_ambiguous', 'unavailable'], true)) {
                        $clinicalStatus = 'patient_not_found';
                        $openMrsSourceStatus = 'patient_not_found';
                    }
                }

                // Apabila klien meminta khusus sumber OpenMRS saja (?source=openmrs) dan OpenMRS gagal, kembalikan HTTP 503
                if ($sourceFilter === 'openmrs' && $clinicalStatus === 'unavailable') {
                    return $this->failure('Gagal mengambil data rekam medis klinik dari OpenMRS.', 503, [
                        'meta' => [
                            'is_partial' => false,
                            'clinical_status' => 'unavailable',
                            'reason' => $clinicalError,
                            'source_status' => [
                                'openmrs' => 'unavailable',
                                'self_reported' => 'skipped',
                            ],
                        ],
                    ]);
                }
            }
        }

        // 3. Gabungkan dan urutkan berdasarkan tanggal (descending), tanpa menyamarkan sumber & status verifikasi
        $combined = array_merge($clinicalItems, $selfReportedItems);
        usort($combined, function (array $a, array $b): int {
            $dateCompare = strcmp((string) ($b['recorded_at'] ?? ''), (string) ($a['recorded_at'] ?? ''));
            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });

        $total = count($combined);
        $offset = ($page - 1) * $perPage;
        $pagedItems = array_slice($combined, $offset, $perPage);
        $isPartial = $sourceFilter === 'all' && $clinicalStatus === 'unavailable';
        $message = $isPartial
            ? 'Riwayat kesehatan mandiri berhasil diambil (layanan rekam medis klinik OpenMRS sedang tidak tersedia).'
            : 'Riwayat kesehatan gabungan berhasil diambil.';

        return $this->success($message, [
            'data' => array_values($pagedItems),
            'meta' => [
                'is_partial' => $isPartial,
                'patient_found' => $patientFound,
                'clinical_status' => $clinicalStatus,
                'clinical_error' => $clinicalError,
                'source_status' => [
                    'openmrs' => $openMrsSourceStatus,
                    'self_reported' => $selfReportedSourceStatus,
                ],
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($offset + count($pagedItems)) < $total,
                'sources' => [
                    'openmrs' => [
                        'status' => $openMrsSourceStatus,
                        'verification' => 'clinical',
                        'count' => count($clinicalItems),
                    ],
                    'self_reported' => [
                        'status' => $selfReportedSourceStatus,
                        'verification' => 'patient_reported',
                        'count' => count($selfReportedItems),
                    ],
                ],
            ],
        ]);
    }

    /**
     * Format catatan self-reported dari PostgreSQL Laravel dengan penanda sumber `self_reported`
     * dan `verification = patient_reported` (tidak pernah disebut sebagai diagnosis klinis terkonfirmasi).
     *
     * @return array<string, mixed>
     */
    private function formatSelfReportedHistoryItem(PersonalMedicalRecord $record): array
    {
        $visitDate = $record->visit_date?->format('Y-m-d');
        $recordType = is_string($record->record_type) && $record->record_type !== ''
            ? $record->record_type
            : 'visit_note';

        $reportedCondition = is_string($record->reported_condition) && trim($record->reported_condition) !== ''
            ? trim($record->reported_condition)
            : null;

        return [
            'id' => 'self-'.$record->personal_medical_record_id,
            'personal_medical_record_id' => $record->personal_medical_record_id,
            'type' => $recordType,
            'title' => $reportedCondition ?? $record->complaint,
            'description' => $record->complaint,
            'facility_name' => $record->facility_name,
            'reported_condition' => $reportedCondition,
            'diagnosis' => null, // Self-reported bukan diagnosis klinis terkonfirmasi
            'complaint' => $record->complaint,
            'medications_reported' => $record->medications,
            'notes' => $record->notes,
            'recorded_at' => $visitDate,
            'visit_date' => $visitDate,
            'source' => 'self_reported',
            'source_label' => 'Catatan Mandiri (Dilaporkan Pengguna)',
            'verification' => 'patient_reported',
        ];
    }

    /**
     * Format encounter klinis dari OpenMRS dengan penanda sumber `openmrs` dan `verification = clinical`.
     *
     * @param  array<string, mixed>  $encounter
     * @return array<string, mixed>
     */
    private function formatClinicalHistoryItem(array $encounter): array
    {
        $uuid = (string) ($encounter['encounter_uuid'] ?? '');
        $diagnosis = $encounter['diagnosis'] ?? null;
        $complaint = $encounter['complaint'] ?? null;
        $encounterType = $encounter['encounter_type'] ?? 'Pemeriksaan Klinis';

        return [
            'id' => 'openmrs-'.$uuid,
            'encounter_uuid' => $uuid ?: null,
            'type' => $diagnosis !== null ? 'diagnosis' : 'clinical_encounter',
            'title' => $diagnosis ?? ($complaint ?? $encounterType),
            'description' => $complaint ?? ($diagnosis ?? $encounterType),
            'facility_name' => $encounter['facility_name'] ?? null,
            'encounter_type' => $encounterType,
            'diagnosis' => $diagnosis,
            'complaint' => $complaint,
            'observations' => $encounter['observations'] ?? [],
            'medications' => $encounter['medications'] ?? [],
            'recorded_at' => $encounter['visit_date'] ?? null,
            'visit_date' => $encounter['visit_date'] ?? null,
            'source' => 'openmrs',
            'source_label' => 'Rekam Medis Klinis (OpenMRS)',
            'verification' => 'clinical',
        ];
    }

    /**
     * Hanya tag singkat yang dicatat ke integration_logs (mis. http_401), tidak pernah pesan mentah.
     */
    private function errorTag(Throwable $e): string
    {
        return $e instanceof RuntimeException ? $e->getMessage() : 'unexpected_error';
    }

    private function patientNotFound(string $reason): JsonResponse
    {
        return $this->success('Data rekam medis klinik tidak ditemukan untuk akun ini.', [
            'data' => [],
            'meta' => ['patient_found' => false, 'reason' => $reason],
        ]);
    }

    private function success(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    private function failure(string $message, int $status, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => $data], $status);
    }
}
