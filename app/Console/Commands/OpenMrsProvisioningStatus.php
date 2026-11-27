<?php

namespace App\Console\Commands;

use App\Models\ClinicalRecordSync;
use App\Models\OpenmrsConfig;
use App\Models\OpenmrsPatientLink;
use App\Services\OpenMrsPatientService;
use App\Services\OpenMrsService;
use App\Services\OpenMrsUrlValidator;
use App\Services\OpenMrsVitalSignsService;
use App\Services\PatientProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class OpenMrsProvisioningStatus extends Command
{
    protected $signature = 'openmrs:provisioning-status
        {--recover : Lakukan rekonsiliasi GET ke OpenMRS untuk record needs_reconciliation dan stale provisioning}
        {--stale-minutes=10 : Batas menit untuk menganggap status provisioning tertinggal (stale) akibat worker berhenti}
        {--no-requeue : Hanya rekonsiliasi GET; jika Patient belum ada di OpenMRS, tandai failed tanpa menjadwalkan ulang}';

    protected $description = 'Periksa kesiapan konfigurasi OpenMRS Patient Provisioning, ringkasan jumlah status, dan jalankan recovery aman berbasis rekonsiliasi GET.';

    public function handle(
        OpenMrsService $openMrs,
        OpenMrsPatientService $patientService,
        PatientProvisioningService $provisioningService,
        OpenMrsVitalSignsService $vitalSignsService,
        OpenMrsUrlValidator $urlValidator,
    ): int {
        $staleMinutes = max(1, (int) $this->option('stale-minutes'));
        $staleCutoff = now()->subMinutes($staleMinutes);

        $configAudit = $this->auditConfiguration($openMrs, $patientService, $urlValidator);
        $this->renderConfigAudit($configAudit);

        $this->newLine();
        $this->renderSchemaAudit();

        $this->newLine();
        $this->renderStatusSummary($staleCutoff, $staleMinutes);

        if (! (bool) $this->option('recover')) {
            return self::SUCCESS;
        }

        $this->newLine();

        if (! Schema::hasTable('openmrs_patient_links')) {
            $this->error('Recovery dibatalkan: Tabel openmrs_patient_links belum dimigrasi.');

            return self::FAILURE;
        }

        $candidateIds = OpenmrsPatientLink::query()
            ->where(function ($query) use ($staleCutoff): void {
                $query->where('status', OpenmrsPatientLink::StatusNeedsReconciliation)
                    ->orWhere(function ($q) use ($staleCutoff): void {
                        $q->where('status', OpenmrsPatientLink::StatusProvisioning)
                            ->where(function ($sub) use ($staleCutoff): void {
                                $sub->whereNull('last_attempt_at')
                                    ->orWhere('last_attempt_at', '<=', $staleCutoff);
                            });
                    });
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $syncCandidateIds = Schema::hasTable('clinical_record_syncs')
            ? ClinicalRecordSync::query()
                ->where(function ($query) use ($staleCutoff): void {
                    $query->where('sync_status', ClinicalRecordSync::StatusNeedsReconciliation)
                        ->orWhere(function ($q) use ($staleCutoff): void {
                            $q->where('sync_status', ClinicalRecordSync::StatusProcessing)
                                ->where(function ($sub) use ($staleCutoff): void {
                                    $sub->whereNull('last_attempt_at')
                                        ->orWhere('last_attempt_at', '<=', $staleCutoff);
                                });
                        });
                })
                ->orderBy('id')
                ->pluck('id')
                ->all()
            : [];

        $candidateCount = count($candidateIds) + count($syncCandidateIds);

        if ($candidateCount === 0) {
            $this->info('Tidak ada record needs_reconciliation atau stale provisioning yang memerlukan recovery.');

            return self::SUCCESS;
        }

        $this->line("Ditemukan {$candidateCount} record yang memerlukan rekonsiliasi/recovery.");

        if ($configAudit['active_config'] === null || ! $configAudit['openmrs_connection_config_valid']) {
            $this->error('Recovery dibatalkan: Konfigurasi koneksi OpenMRS aktif belum tersedia atau tidak valid.');

            return self::FAILURE;
        }

        $requeueIfAbsent = ! (bool) $this->option('no-requeue');
        if ($requeueIfAbsent && count($candidateIds) > 0 && ! $configAudit['provisioning_prereqs_valid']) {
            $this->error('Recovery dengan re-queue dibatalkan: Prasyarat konfigurasi provisioning belum lengkap ('.implode('; ', $configAudit['errors']).').');

            return self::FAILURE;
        }

        if (! $this->confirm("Lanjutkan rekonsiliasi GET ke OpenMRS untuk {$candidateCount} record?", false)) {
            $this->warn('Recovery dibatalkan oleh operator. Tidak ada status yang diubah.');

            return self::SUCCESS;
        }

        /** @var OpenmrsConfig $activeConfig */
        $activeConfig = $configAudit['active_config'];

        $outcomes = [
            'reconciled_linked' => 0,
            'requeued_pending' => 0,
            'marked_failed' => 0,
            'awaiting_profile' => 0,
            'awaiting_consent' => 0,
            'already_linked' => 0,
            'conflict' => 0,
            'reconciliation_failed' => 0,
            'skipped' => 0,
            'reconciled_voided' => 0,
            'reconciled_updated' => 0,
            'reconciled_synced' => 0,
        ];

        foreach ($candidateIds as $linkId) {
            $result = $provisioningService->reconcileAndRecoverLink((int) $linkId, $activeConfig, $requeueIfAbsent);
            $outcomes[$result] = ($outcomes[$result] ?? 0) + 1;
        }

        foreach ($syncCandidateIds as $syncId) {
            $result = $vitalSignsService->reconcileClinicalRecordSync((int) $syncId, $activeConfig, $requeueIfAbsent);
            $outcomes[$result] = ($outcomes[$result] ?? 0) + 1;
        }

        $this->info('Recovery selesai dieksekusi.');
        foreach ($outcomes as $key => $count) {
            $this->line("  {$key}: {$count}");
        }

        return self::SUCCESS;
    }

    private function renderSchemaAudit(): void
    {
        $hasPatientLinks = Schema::hasTable('openmrs_patient_links');
        $hasPersonUuid = $hasPatientLinks && Schema::hasColumn('openmrs_patient_links', 'person_uuid');
        $hasClinicalSyncs = Schema::hasTable('clinical_record_syncs');
        $hasCalorieEstimations = Schema::hasTable('calorie_estimations');

        $this->line('[Database Schema Compatibility]');
        $this->line('  openmrs_patient_links: '.($hasPatientLinks ? 'present' : 'MISSING'));
        $this->line('  openmrs_patient_links.person_uuid: '.($hasPersonUuid ? 'present' : 'MISSING'));
        $this->line('  clinical_record_syncs: '.($hasClinicalSyncs ? 'present' : 'MISSING'));
        $this->line('  calorie_estimations: '.($hasCalorieEstimations ? 'present' : 'MISSING'));
    }

    /**
     * @return array{
     *     enabled: bool,
     *     identifier_type_valid: bool,
     *     location_status: string,
     *     prefix: string,
     *     check_digit: string,
     *     check_digit_valid: bool,
     *     queue: string,
     *     active_config: OpenmrsConfig|null,
     *     openmrs_connection_config_valid: bool,
     *     provisioning_prereqs_valid: bool,
     *     errors: list<string>
     * }
     */
    private function auditConfiguration(
        OpenMrsService $openMrs,
        OpenMrsPatientService $patientService,
        OpenMrsUrlValidator $urlValidator,
    ): array {
        $errors = [];
        $enabled = (bool) config('services.openmrs.patient_provisioning.enabled', false);
        if (! $enabled) {
            $errors[] = 'OPENMRS_PATIENT_PROVISIONING_ENABLED is false (disabled by default)';
        }

        $identifierTypeUuid = trim((string) config('services.openmrs.patient_provisioning.identifier_type_uuid', ''));
        $identifierTypeValid = $this->isValidUuid($identifierTypeUuid);
        if (! $identifierTypeValid) {
            $errors[] = 'OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID is missing or not a valid UUID';
        }

        $locationUuid = trim((string) config('services.openmrs.patient_provisioning.identifier_location_uuid', ''));
        if ($locationUuid === '') {
            $locationStatus = 'MISSING (required)';
            $locationValid = false;
            $errors[] = 'OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is required';
        } elseif ($this->isValidUuid($locationUuid)) {
            $locationStatus = 'configured (valid UUID)';
            $locationValid = true;
        } else {
            $locationStatus = 'INVALID UUID';
            $locationValid = false;
            $errors[] = 'OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is not a valid UUID';
        }

        $prefix = (string) config('services.openmrs.patient_provisioning.identifier_prefix', 'MR');
        $checkDigit = strtolower((string) config('services.openmrs.patient_provisioning.identifier_check_digit', 'luhn_mod30'));
        $checkDigitValid = in_array($checkDigit, ['luhn_mod30', 'luhn', 'none'], true);
        if (! $checkDigitValid) {
            $errors[] = 'OPENMRS_PATIENT_IDENTIFIER_CHECK_DIGIT is invalid (must be luhn_mod30, luhn, or none)';
        }

        $queue = (string) config('services.openmrs.patient_provisioning.queue', 'default');

        $activeConfig = null;
        $connectionConfigValid = false;

        try {
            $activeConfig = $openMrs->getActiveConfig();
            $credential = json_decode((string) $activeConfig->credential, true);
            $hasCredential = is_array($credential)
                && isset($credential['username'], $credential['password'])
                && trim((string) $credential['username']) !== ''
                && (string) $credential['password'] !== '';

            if (! $hasCredential) {
                $errors[] = 'Active OpenMRS configuration credential format is invalid';
            } else {
                try {
                    $urlValidator->validate($activeConfig->endpoint_url);
                    $connectionConfigValid = true;
                } catch (InvalidArgumentException) {
                    $errors[] = 'Active OpenMRS endpoint URL is rejected by SSRF/URL policy';
                }
            }
        } catch (RuntimeException) {
            $errors[] = 'No active OpenMRS configuration found in openmrs_configs table';
        }

        if (! Schema::hasTable('openmrs_patient_links')) {
            $errors[] = 'Database table openmrs_patient_links does not exist yet (migration pending)';
        }

        $provisioningPrereqsValid = $enabled && $identifierTypeValid && $locationValid && $checkDigitValid;

        return [
            'enabled' => $enabled,
            'identifier_type_valid' => $identifierTypeValid,
            'location_status' => $locationStatus,
            'prefix' => $prefix,
            'check_digit' => $checkDigit,
            'check_digit_valid' => $checkDigitValid,
            'queue' => $queue,
            'active_config' => $activeConfig,
            'openmrs_connection_config_valid' => $connectionConfigValid,
            'provisioning_prereqs_valid' => $provisioningPrereqsValid,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, mixed>  $audit
     */
    private function renderConfigAudit(array $audit): void
    {
        $this->line('[Configuration Audit]');
        $this->line('  provisioning_enabled: '.($audit['enabled'] ? 'yes' : 'no'));
        $this->line('  identifier_type_uuid: '.($audit['identifier_type_valid'] ? 'configured (valid UUID)' : 'MISSING or INVALID'));
        $this->line('  identifier_location_uuid: '.$audit['location_status']);
        $this->line('  identifier_prefix: '.$audit['prefix']);
        $this->line('  identifier_check_digit: '.$audit['check_digit'].($audit['check_digit_valid'] ? '' : ' (INVALID)'));
        $this->line('  queue: '.$audit['queue']);
        $this->line('  openmrs_active_config: '.($audit['openmrs_connection_config_valid'] ? 'present & valid' : 'MISSING or INVALID'));

        if ($audit['errors'] === []) {
            $this->info('  readiness: READY');
        } else {
            $this->warn('  readiness: NOT READY');
            foreach ($audit['errors'] as $error) {
                $this->line('    - '.$error);
            }
        }
    }

    private function renderStatusSummary(mixed $staleCutoff, int $staleMinutes): void
    {
        $this->line('[Provisioning Status Summary]');

        if (! Schema::hasTable('openmrs_patient_links')) {
            $this->warn('  table openmrs_patient_links: not migrated yet');

            return;
        }

        $counts = OpenmrsPatientLink::query()
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        $statuses = [
            OpenmrsPatientLink::StatusAwaitingProfile,
            OpenmrsPatientLink::StatusAwaitingConsent,
            OpenmrsPatientLink::StatusPending,
            OpenmrsPatientLink::StatusProvisioning,
            OpenmrsPatientLink::StatusLinked,
            OpenmrsPatientLink::StatusNeedsReconciliation,
            OpenmrsPatientLink::StatusFailed,
        ];

        foreach ($statuses as $status) {
            $count = (int) ($counts[$status] ?? 0);
            $this->line("  {$status}: {$count}");
        }

        $staleCount = OpenmrsPatientLink::query()
            ->where('status', OpenmrsPatientLink::StatusProvisioning)
            ->where(function ($query) use ($staleCutoff): void {
                $query->whereNull('last_attempt_at')
                    ->orWhere('last_attempt_at', '<=', $staleCutoff);
            })
            ->count();

        $this->line("  stale_provisioning (>= {$staleMinutes}m): {$staleCount}");

        $errorCounts = OpenmrsPatientLink::query()
            ->whereNotNull('last_error_code')
            ->select('last_error_code', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('last_error_code')
            ->pluck('aggregate', 'last_error_code')
            ->all();

        if ($errorCounts !== []) {
            $this->line('[Error Code Distribution]');
            foreach ($errorCounts as $code => $count) {
                $this->line("  {$code}: {$count}");
            }
        }

        if (Schema::hasTable('clinical_record_syncs')) {
            $syncCounts = ClinicalRecordSync::query()
                ->select('sync_status', DB::raw('COUNT(*) as aggregate'))
                ->groupBy('sync_status')
                ->pluck('aggregate', 'sync_status')
                ->all();

            $this->newLine();
            $this->line('[Clinical Record Sync Summary]');
            foreach ([
                ClinicalRecordSync::StatusPending,
                ClinicalRecordSync::StatusProcessing,
                ClinicalRecordSync::StatusSynced,
                ClinicalRecordSync::StatusNeedsReconciliation,
                ClinicalRecordSync::StatusFailed,
                ClinicalRecordSync::StatusVoided,
            ] as $syncStatus) {
                $this->line('  '.$syncStatus.': '.(int) ($syncCounts[$syncStatus] ?? 0));
            }

            $deferredVoidCount = ClinicalRecordSync::query()
                ->where('sync_status', ClinicalRecordSync::StatusNeedsReconciliation)
                ->where('last_error_code', OpenMrsVitalSignsService::ERROR_NOT_ENABLED)
                ->count();

            if ($deferredVoidCount > 0) {
                $this->line("  note: {$deferredVoidCount} needs_reconciliation (vital_signs_not_enabled) — void tertunda menunggu OPENMRS_VITAL_SIGNS_SYNC_ENABLED=true");
            }
        }
    }

    private function isValidUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1
            || preg_match('/^[0-9a-f]{32,38}$/i', $value) === 1;
    }
}
