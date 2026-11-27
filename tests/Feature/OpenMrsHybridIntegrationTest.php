<?php

use App\Jobs\SyncClinicalMeasurementsJob;
use App\Jobs\SyncOpenMrsPatientDemographicsJob;
use App\Models\CalorieEstimation;
use App\Models\ClinicalRecordSync;
use App\Models\HealthRecord;
use App\Models\OpenmrsConfig;
use App\Models\OpenmrsPatientLink;
use App\Models\PersonalMedicalRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\OpenMrsVitalSignsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(DatabaseTransactions::class);

beforeEach(function () {
    Http::preventStrayRequests();
    OpenmrsConfig::query()->update(['is_active' => false]);
    config([
        'services.openmrs.allowed_hosts' => [],
        'services.openmrs.enforce_https' => false,
        'services.openmrs.allow_local_network' => true,
        'services.openmrs.strict_ssrf' => false,
        'services.openmrs.patient_provisioning.enabled' => true,
        'services.openmrs.patient_provisioning.sync_demographics_on_update' => true,
        'services.openmrs.patient_provisioning.identifier_type_uuid' => '05a29f94-c0ed-11e2-94be-8c13b969e334',
        'services.openmrs.patient_provisioning.identifier_location_uuid' => '8d6c993e-c2cc-11de-8d13-0010c6dffd0f',
        'services.openmrs.vital_signs.enabled' => true,
        'services.openmrs.vital_signs.encounter_type_uuid' => '67a71486-1a54-468f-ac3e-7091a9a79584',
        'services.openmrs.vital_signs.location_uuid' => '8d6c993e-c2cc-11de-8d13-0010c6dffd0f',
        'services.openmrs.vital_signs.height_concept_uuid' => '5090AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
        'services.openmrs.vital_signs.weight_concept_uuid' => '5089AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
        'services.openmrs.vital_signs.bmi_concept_uuid' => null,
        'services.openmrs.vital_signs.systolic_concept_uuid' => '5085AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
        'services.openmrs.vital_signs.diastolic_concept_uuid' => '5086AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    ]);
});

function hybridUser(array $attrs = []): User
{
    $role = Role::query()->firstOrCreate(['role_name' => 'USER']);

    return User::factory()->for($role, 'role')->create($attrs);
}

function hybridOpenMrsConfig(
    string $url = 'http://openmrs.example.com',
    string $credential = '{"username":"integration_user","password":"secret-password"}',
): OpenmrsConfig {
    return OpenmrsConfig::create([
        'endpoint_url' => $url,
        'credential' => $credential,
        'is_active' => true,
        'updated_by' => null,
    ]);
}

function hybridLinkedUser(string $patientUuid = '77000000-0000-4000-8000-000000000111', array $attrs = []): User
{
    $user = hybridUser([
        'name' => 'Budi Santoso',
        'gender' => 'MALE',
        'date_of_birth' => '1992-06-15',
        'openmrs_consent_at' => now(),
        ...$attrs,
    ]);

    OpenmrsPatientLink::query()->create([
        'user_id' => $user->user_id,
        'patient_uuid' => $patientUuid,
        'patient_identifier' => 'MR'.str_pad((string) $user->user_id, 6, '0', STR_PAD_LEFT).'Y',
        'status' => OpenmrsPatientLink::StatusLinked,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]);

    return $user;
}

// =========================================================================
// 1. PROFILE DEMOGRAPHIC SYNC & PATIENT STATUS
// =========================================================================

test('GET /api/profile/openmrs-status returns authenticated user consent and patient provisioning status', function () {
    $user = hybridLinkedUser('77000000-0000-4000-8000-000000000101');
    Sanctum::actingAs($user);

    $this->getJson('/api/profile/openmrs-status')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user_id', $user->user_id)
        ->assertJsonPath('data.consent_given', true)
        ->assertJsonPath('data.demographic_profile_complete', true)
        ->assertJsonPath('data.provisioning_status', OpenmrsPatientLink::StatusLinked)
        ->assertJsonPath('data.is_linked', true);
});

test('updating demographic profile on linked user resolves distinct person_uuid from OpenMRS Patient representation and updates Person without creating a new Patient', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000202';
    $personUuid = '66000000-0000-4000-8000-000000000999';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();

    $this->patchJson('/api/profile', [
        'name' => 'Budi Santoso Wijaya',
        'date_of_birth' => '1992-06-20',
    ])->assertOk();

    Queue::assertPushed(SyncOpenMrsPatientDemographicsJob::class, function (SyncOpenMrsPatientDemographicsJob $job) use ($user) {
        return $job->userId === $user->user_id;
    });

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient/'.$patientUuid.'*' => Http::response([
            'uuid' => $patientUuid,
            'person' => [
                'uuid' => $personUuid,
            ],
        ], 200),
        'openmrs.example.com/ws/rest/v1/person/'.$personUuid => Http::response([
            'uuid' => $personUuid,
        ], 200),
    ]);

    app()->call([new SyncOpenMrsPatientDemographicsJob($user->user_id), 'handle']);

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->patient_uuid)->toBe($patientUuid)
        ->and($link->person_uuid)->toBe($personUuid);

    Http::assertSent(function (Request $request) use ($personUuid) {
        $body = $request->data();

        return $request->method() === 'POST'
            && $request->url() === 'http://openmrs.example.com/ws/rest/v1/person/'.$personUuid
            && ($body['names'][0]['givenName'] ?? null) === 'Budi Santoso'
            && ($body['names'][0]['familyName'] ?? null) === 'Wijaya'
            && ($body['gender'] ?? null) === 'M'
            && ($body['birthdate'] ?? null) === '1992-06-20';
    });

    // Pastikan TIDAK PERNAH mengirim POST ke /person/{patientUuid} yang salah ataupun membuat Patient baru
    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/ws/rest/v1/person/'.$patientUuid));
    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/ws/rest/v1/patient'));
});

// =========================================================================
// 2. BMI & BLOOD PRESSURE -> OPENMRS ENCOUNTER & OBSERVATIONS SYNC
// =========================================================================

test('BMI measurement (163 cm, 62 kg) calculates BMI 23.34 and syncs Height & Weight Observations under one OpenMRS Encounter', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000303';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();

    $response = $this->postJson('/api/health-records', [
        'height' => 163,
        'weight' => 62,
        'recorded_at' => '2026-11-25T09:00:00+07:00',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.height', '163.00')
        ->assertJsonPath('data.weight', '62.00')
        ->assertJsonPath('data.bmi', '23.34')
        ->assertJsonPath('data.bmi_category', 'IDEAL')
        ->assertJsonPath('data.clinical_record_sync.sync_status', ClinicalRecordSync::StatusPending);

    $healthRecordId = (int) $response->json('data.health_record_id');
    $sync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();

    expect($sync->record_type)->toBe(ClinicalRecordSync::TypeBmi)
        ->and($sync->sync_status)->toBe(ClinicalRecordSync::StatusPending)
        ->and($sync->encounter_uuid)->toBeNull();

    Queue::assertPushed(SyncClinicalMeasurementsJob::class, fn (SyncClinicalMeasurementsJob $job) => $job->syncId === $sync->id);

    $createdEncounterUuid = '88000000-0000-4000-8000-000000000001';
    $heightObsUuid = '99000000-0000-4000-8000-000000000001';
    $weightObsUuid = '99000000-0000-4000-8000-000000000002';

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => Http::response([
            'uuid' => $createdEncounterUuid,
            'obs' => [
                [
                    'uuid' => $heightObsUuid,
                    'concept' => ['uuid' => '5090AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                    'value' => 163.0,
                ],
                [
                    'uuid' => $weightObsUuid,
                    'concept' => ['uuid' => '5089AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                    'value' => 62.0,
                ],
            ],
        ], 201),
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusSynced)
        ->and($sync->encounter_uuid)->toBe($createdEncounterUuid)
        ->and($sync->observation_uuids['height'] ?? null)->toBe($heightObsUuid)
        ->and($sync->observation_uuids['weight'] ?? null)->toBe($weightObsUuid)
        ->and($sync->synced_at)->not->toBeNull();

    Http::assertSent(function (Request $request) use ($patientUuid) {
        if ($request->method() !== 'POST' || $request->url() !== 'http://openmrs.example.com/ws/rest/v1/encounter') {
            return false;
        }
        $body = $request->data();
        $obs = $body['obs'] ?? [];

        return ($body['patient'] ?? null) === $patientUuid
            && ($body['encounterType'] ?? null) === '67a71486-1a54-468f-ac3e-7091a9a79584'
            && count($obs) === 2
            && ($obs[0]['concept'] ?? null) === '5090aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
            && (float) ($obs[0]['value'] ?? 0) === 163.0
            && ($obs[1]['concept'] ?? null) === '5089aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
            && (float) ($obs[1]['value'] ?? 0) === 62.0;
    });
});

test('blood pressure measurement (120/80 mmHg) syncs two separate Observations (Systolic & Diastolic) linked to the same Encounter', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000404';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();

    $firstResponse = $this->postJson('/api/health-records', [
        'systolic' => 120,
        'diastolic' => 80,
        'recorded_at' => '2026-11-24T08:00:00+07:00',
    ])->assertCreated();

    $secondResponse = $this->postJson('/api/health-records', [
        'systolic' => 135,
        'diastolic' => 88,
        'recorded_at' => '2026-11-25T08:00:00+07:00',
    ])->assertCreated();

    $sync1 = ClinicalRecordSync::query()->where('health_record_id', $firstResponse->json('data.health_record_id'))->firstOrFail();
    $sync2 = ClinicalRecordSync::query()->where('health_record_id', $secondResponse->json('data.health_record_id'))->firstOrFail();

    // Pastikan pengukuran baru membuat record baru dan tidak menimpa record lama
    expect($sync1->id)->not->toBe($sync2->id)
        ->and($sync1->record_type)->toBe(ClinicalRecordSync::TypeBloodPressure)
        ->and($sync1->payload['blood_pressure_unit'])->toBe('mmHg');

    $encUuid1 = '88000000-0000-4000-8000-000000000011';
    $sysObsUuid = '99000000-0000-4000-8000-000000000011';
    $diaObsUuid = '99000000-0000-4000-8000-000000000012';

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => Http::response([
            'uuid' => $encUuid1,
            'obs' => [
                [
                    'uuid' => $sysObsUuid,
                    'concept' => ['uuid' => '5085AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                    'value' => 120,
                ],
                [
                    'uuid' => $diaObsUuid,
                    'concept' => ['uuid' => '5086AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                    'value' => 80,
                ],
            ],
        ], 201),
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync1->id), 'handle']);

    $sync1->refresh();
    expect($sync1->sync_status)->toBe(ClinicalRecordSync::StatusSynced)
        ->and($sync1->encounter_uuid)->toBe($encUuid1)
        ->and($sync1->observation_uuids['systolic'] ?? null)->toBe($sysObsUuid)
        ->and($sync1->observation_uuids['diastolic'] ?? null)->toBe($diaObsUuid);
});

test('clinical vital signs history endpoint calculates BMI strictly from height and weight paired in the same OpenMRS Encounter', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000505';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response([
            'results' => [
                // Encounter 1: memiliki pasangan lengkap Height (163 cm) + Weight (62 kg) + BP (120/80)
                [
                    'uuid' => '88000000-0000-4000-8000-000000000101',
                    'encounterDatetime' => '2026-11-25T09:00:00.000+0700',
                    'obs' => [
                        ['concept' => ['uuid' => '5090AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], 'value' => 163],
                        ['concept' => ['uuid' => '5089AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], 'value' => 62],
                        ['concept' => ['uuid' => '5085AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], 'value' => 120],
                        ['concept' => ['uuid' => '5086AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], 'value' => 80],
                    ],
                ],
                // Encounter 2: hanya memiliki Weight (65 kg) tanpa Height di sesi tersebut -> BMI harus null, tidak boleh meminjam Height dari Encounter 1
                [
                    'uuid' => '88000000-0000-4000-8000-000000000102',
                    'encounterDatetime' => '2026-11-20T09:00:00.000+0700',
                    'obs' => [
                        ['concept' => ['uuid' => '5089AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], 'value' => 65],
                    ],
                ],
            ],
        ], 200),
    ]);

    $response = $this->getJson('/api/health-records/clinical');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.items.0.encounter_uuid', '88000000-0000-4000-8000-000000000101')
        ->assertJsonPath('data.items.0.bmi', 23.34)
        ->assertJsonPath('data.items.0.bmi_category', 'IDEAL')
        ->assertJsonPath('data.items.0.systolic', 120)
        ->assertJsonPath('data.items.0.diastolic', 80)
        ->assertJsonPath('data.items.0.blood_pressure_unit', 'mmHg')
        ->assertJsonPath('data.items.1.encounter_uuid', '88000000-0000-4000-8000-000000000102')
        ->assertJsonPath('data.items.1.weight', 65)
        ->assertJsonPath('data.items.1.height', null)
        ->assertJsonPath('data.items.1.bmi', null)
        ->assertJsonCount(1, 'data.bmi_trend')
        ->assertJsonCount(1, 'data.blood_pressure_trend');
});

test('SyncClinicalMeasurementsJob handles POST timeout with GET reconciliation and locks needs_reconciliation when unconfirmed', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000606';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 125,
        'diastolic' => 82,
        'recorded_at' => '2026-11-25T10:00:00+07:00',
    ])->assertCreated();

    $sync = ClinicalRecordSync::query()->where('health_record_id', $resp->json('data.health_record_id'))->firstOrFail();

    $postAttempts = 0;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => function () use (&$postAttempts) {
            $postAttempts++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        },
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($sync->last_error_code)->toBe('connection_failed')
        ->and($sync->synced_at)->toBeNull()
        ->and($postAttempts)->toBe(1);

    // Eksekusi ulang Job pada status needs_reconciliation tidak boleh mengirim POST ulang
    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);
    expect($postAttempts)->toBe(1);
});

// =========================================================================
// 3. FOOD CALORIE ESTIMATION HISTORY & ISOLATION
// =========================================================================

test('calorie estimation persists history in Laravel with dummy source, supports CRUD by owner, blocks other users, and never calls OpenMRS', function () {
    Storage::fake('local');
    Http::fake();

    $owner = hybridUser();
    $otherUser = hybridUser();

    Sanctum::actingAs($owner);

    $file = UploadedFile::fake()->image('nasi-ayam.jpg', 800, 600)->size(1200);

    $createResponse = $this->postJson('/api/calorie-estimation', [
        'image' => $file,
        'food_name' => 'Nasi Ayam Panggang',
        'notes' => 'Makan siang',
    ]);

    $createResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.is_mock', true)
        ->assertJsonPath('data.source', 'dummy')
        ->assertJsonPath('data.food_name', 'Nasi Ayam Panggang');

    $calorieId = (int) $createResponse->json('data.calorie_estimation_id');
    expect($calorieId)->toBeGreaterThan(0);

    // Pastikan tersimpan di PostgreSQL Laravel dengan storage path (bukan binary)
    $record = CalorieEstimation::query()->findOrFail($calorieId);
    expect($record->source)->toBe('dummy')
        ->and($record->is_mock)->toBeTrue()
        ->and($record->getRawOriginal('image_path'))->toStartWith('calorie-estimates/');

    // Owner dapat melihat daftar dan detail riwayat makanan
    $this->getJson('/api/calorie-estimation')
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.calorie_estimation_id', $calorieId);

    $this->getJson("/api/calorie-estimation/{$calorieId}")
        ->assertOk()
        ->assertJsonPath('data.food_name', 'Nasi Ayam Panggang');

    // Owner dapat memperbarui catatan makanan
    $this->patchJson("/api/calorie-estimation/{$calorieId}", [
        'food_name' => 'Nasi Ayam & Sayur',
        'notes' => 'Porsi dikurangi',
    ])->assertOk()
        ->assertJsonPath('data.food_name', 'Nasi Ayam & Sayur');

    // User lain TIDAK DAPAT membaca, mengubah, atau menghapus riwayat milik owner
    Sanctum::actingAs($otherUser);

    $this->getJson('/api/calorie-estimation')
        ->assertOk()
        ->assertJsonCount(0, 'data.data');

    $this->getJson("/api/calorie-estimation/{$calorieId}")->assertNotFound();
    $this->patchJson("/api/calorie-estimation/{$calorieId}", ['food_name' => 'Hack'])->assertNotFound();
    $this->deleteJson("/api/calorie-estimation/{$calorieId}")->assertNotFound();

    // Owner dapat menghapus catatan makanannya
    Sanctum::actingAs($owner);
    $this->deleteJson("/api/calorie-estimation/{$calorieId}")->assertOk();
    expect(CalorieEstimation::query()->find($calorieId))->toBeNull();

    // Pastikan fitur kalori tidak pernah mengirim request ke OpenMRS
    Http::assertNothingSent();
});

// =========================================================================
// 4. UNIFIED MEDICAL HISTORY (SELF-REPORTED VS OPENMRS CLINICAL)
// =========================================================================

test('GET /api/medical-history merges OpenMRS clinical records and self-reported records with distinct source and verification labels', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000707';
    $user = hybridLinkedUser($patientUuid);
    $otherUser = hybridUser();

    // Buat catatan self-reported milik user
    PersonalMedicalRecord::query()->create([
        'user_id' => $user->user_id,
        'visit_date' => '2026-11-22',
        'facility_name' => 'Catatan Rumah',
        'record_type' => 'medication_history',
        'reported_condition' => 'Maag kambuh',
        'complaint' => 'Nyeri ulu hati setelah makan pedas',
        'medications' => 'Omeprazole 20mg',
        'notes' => 'Beli di apotek',
        'source' => 'USER_REPORTED',
    ]);

    // Buat catatan milik user lain (tidak boleh bocor)
    PersonalMedicalRecord::query()->create([
        'user_id' => $otherUser->user_id,
        'visit_date' => '2026-11-23',
        'facility_name' => 'Klinik Rahasia',
        'complaint' => 'DATA-ORANG-LAIN',
        'source' => 'USER_REPORTED',
    ]);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response([
            'results' => [
                [
                    'uuid' => 'enc-clinical-001',
                    'encounterType' => ['display' => 'Visit Note'],
                    'encounterDatetime' => '2026-11-20T09:00:00.000+0700',
                    'location' => ['display' => 'RSUD Utama'],
                    'diagnoses' => [
                        [
                            'diagnosis' => [
                                'coded' => ['display' => 'Gastritis Akut'],
                            ],
                        ],
                    ],
                    'obs' => [
                        [
                            'concept' => ['display' => 'Chief Complaint'],
                            'value' => 'Mual dan nyeri lambung',
                        ],
                    ],
                    'orders' => [
                        [
                            'type' => 'drugorder',
                            'drug' => ['display' => 'Sucralfate 500mg'],
                            'dose' => 1,
                            'doseUnits' => ['display' => 'Tablet'],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $response = $this->getJson('/api/medical-history');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.meta.clinical_status', 'loaded')
        ->assertJsonPath('data.meta.total', 2)
        // Item 0 (terbaru: 2026-11-22) adalah self-reported
        ->assertJsonPath('data.data.0.source', 'self_reported')
        ->assertJsonPath('data.data.0.verification', 'patient_reported')
        ->assertJsonPath('data.data.0.reported_condition', 'Maag kambuh')
        ->assertJsonPath('data.data.0.diagnosis', null)
        ->assertJsonPath('data.data.0.medications_reported', 'Omeprazole 20mg')
        // Item 1 (2026-11-20) adalah clinical OpenMRS
        ->assertJsonPath('data.data.1.source', 'openmrs')
        ->assertJsonPath('data.data.1.verification', 'clinical')
        ->assertJsonPath('data.data.1.diagnosis', 'Gastritis Akut')
        ->assertJsonPath('data.data.1.medications.0.drug', 'Sucralfate 500mg');

    expect($response->getContent())->not->toContain('DATA-ORANG-LAIN');
});

test('GET /api/medical-history returns partial response with self-reported records still accessible when OpenMRS is unreachable, and 503 when source=openmrs is requested exclusively', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000808';
    $user = hybridLinkedUser($patientUuid);

    PersonalMedicalRecord::query()->create([
        'user_id' => $user->user_id,
        'visit_date' => '2026-11-24',
        'facility_name' => 'Catatan Mandiri Rumah',
        'record_type' => 'allergy',
        'reported_condition' => 'Alergi Udang',
        'complaint' => 'Gatal-gatal setelah makan udang',
        'medications' => 'Cetirizine 10mg',
        'source' => 'USER_REPORTED',
    ]);

    Sanctum::actingAs($user);

    Http::fake([
        'openmrs.example.com/*' => Http::response(['error' => 'Internal Server Error'], 500),
    ]);

    // Mode default (source=all): tetap mengembalikan catatan self-reported dengan flag is_partial = true
    $this->getJson('/api/medical-history')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.meta.is_partial', true)
        ->assertJsonPath('data.meta.clinical_status', 'unavailable')
        ->assertJsonPath('data.meta.source_status.openmrs', 'unavailable')
        ->assertJsonPath('data.meta.source_status.self_reported', 'available')
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.source', 'self_reported')
        ->assertJsonPath('data.data.0.verification', 'patient_reported')
        ->assertJsonPath('data.data.0.reported_condition', 'Alergi Udang');

    // Mode khusus OpenMRS (?source=openmrs): mengembalikan 503 karena satu-satunya sumber yang diminta sedang gagal
    $this->getJson('/api/medical-history?source=openmrs')
        ->assertStatus(503)
        ->assertJsonPath('success', false)
        ->assertJsonPath('data.meta.clinical_status', 'unavailable')
        ->assertJsonPath('data.meta.source_status.openmrs', 'unavailable');
});

test('SyncClinicalMeasurementsJob reconciles via GET after POST timeout when Encounter was created on OpenMRS', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000901';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'height' => 170,
        'weight' => 65,
        'recorded_at' => '2026-11-25T11:00:00+07:00',
    ])->assertCreated();

    $sync = ClinicalRecordSync::query()->where('health_record_id', $resp->json('data.health_record_id'))->firstOrFail();
    $reconciledEncUuid = '88000000-0000-4000-8000-000000000901';

    $getCalls = 0;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => function () use (&$getCalls, $reconciledEncUuid) {
            $getCalls++;
            if ($getCalls === 1) {
                return Http::response(['results' => []], 200);
            }

            return Http::response([
                'results' => [
                    [
                        'uuid' => $reconciledEncUuid,
                        'encounterDatetime' => '2026-11-25T11:00:00.000+0700',
                        'obs' => [
                            [
                                'uuid' => '99000000-0000-4000-8000-000000000911',
                                'concept' => ['uuid' => '5090AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                                'value' => 170.0,
                            ],
                            [
                                'uuid' => '99000000-0000-4000-8000-000000000912',
                                'concept' => ['uuid' => '5089AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                                'value' => 65.0,
                            ],
                        ],
                    ],
                ],
            ], 200);
        },
        'openmrs.example.com/ws/rest/v1/encounter' => fn () => throw new ConnectionException('Read timed out'),
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusSynced)
        ->and($sync->encounter_uuid)->toBe($reconciledEncUuid)
        ->and($sync->synced_at)->not->toBeNull();
});

test('SyncClinicalMeasurementsJob marks failed on HTTP 422 or missing config and never marks synced', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000902';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 120,
        'diastolic' => 80,
        'recorded_at' => '2026-11-25T12:00:00+07:00',
    ])->assertCreated();

    $sync = ClinicalRecordSync::query()->where('health_record_id', $resp->json('data.health_record_id'))->firstOrFail();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => Http::response(['error' => 'Invalid concept'], 422),
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusFailed)
        ->and($sync->last_error_code)->toBe('http_422')
        ->and($sync->synced_at)->toBeNull();
});

test('deleting a synced HealthRecord voids the OpenMRS Encounter without permanent purge and keeps clinical_record_syncs audit trail', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000903';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 118,
        'diastolic' => 76,
        'recorded_at' => '2026-11-25T13:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $sync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $encUuid = '88000000-0000-4000-8000-000000000903';

    $sync->forceFill([
        'encounter_uuid' => $encUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$encUuid.'*' => Http::response(null, 204),
    ]);

    $this->deleteJson("/api/health-records/{$healthRecordId}")
        ->assertOk();

    // Pastikan request DELETE ke OpenMRS adalah soft-void dengan reason wajib (tanpa purge=true)
    Http::assertSent(fn (Request $req) => $req->method() === 'DELETE'
        && str_starts_with($req->url(), 'http://openmrs.example.com/ws/rest/v1/encounter/'.$encUuid)
        && str_contains($req->url(), 'reason=')
        && ! str_contains($req->url(), 'purge'));

    // Baris audit clinical_record_syncs tetap tersimpan dengan status voided
    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusVoided)
        ->and($sync->encounter_uuid)->toBe($encUuid);
});

test('updating a synced HealthRecord voids the old OpenMRS Encounter first, preserves audit trail, and schedules a new sync revision', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000904';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 120,
        'diastolic' => 80,
        'recorded_at' => '2026-11-25T14:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $oldSync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $oldEncUuid = '88000000-0000-4000-8000-000000000904';

    $oldSync->forceFill([
        'encounter_uuid' => $oldEncUuid,
        'observation_uuids' => [
            'systolic' => '99000000-0000-4000-8000-000000000941',
            'diastolic' => '99000000-0000-4000-8000-000000000942',
        ],
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid.'*' => Http::response(null, 204),
    ]);

    $updateResp = $this->patchJson("/api/health-records/{$healthRecordId}", [
        'systolic' => 128,
        'diastolic' => 84,
    ]);

    $updateResp->assertOk()
        ->assertJsonPath('data.systolic', 128)
        ->assertJsonPath('data.diastolic', 84)
        ->assertJsonPath('data.clinical_record_sync.sync_status', ClinicalRecordSync::StatusPending);

    Http::assertSent(fn (Request $req) => $req->method() === 'DELETE'
        && str_starts_with($req->url(), 'http://openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid)
        && str_contains($req->url(), 'reason='));

    $oldSync->refresh();
    expect($oldSync->sync_status)->toBe(ClinicalRecordSync::StatusVoided)
        ->and($oldSync->encounter_uuid)->toBe($oldEncUuid);

    $newSync = ClinicalRecordSync::query()
        ->where('health_record_id', $healthRecordId)
        ->where('id', '!=', $oldSync->id)
        ->firstOrFail();

    expect($newSync->sync_status)->toBe(ClinicalRecordSync::StatusPending)
        ->and($newSync->payload['systolic'])->toBe(128)
        ->and($newSync->payload['diastolic'])->toBe(84)
        ->and($newSync->idempotency_key)->toBe("health-record-{$healthRecordId}-rev-2");

    Queue::assertPushed(SyncClinicalMeasurementsJob::class, fn (SyncClinicalMeasurementsJob $job) => $job->syncId === $newSync->id);
});

test('updating or deleting a synced HealthRecord aborts with 503 and preserves local data if OpenMRS Encounter void fails and remote Encounter is still active', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000905';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 122,
        'diastolic' => 78,
        'recorded_at' => '2026-11-25T15:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $sync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $encUuid = '88000000-0000-4000-8000-000000000905';

    $sync->forceFill([
        'encounter_uuid' => $encUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$encUuid.'*' => function (Request $request) use ($encUuid) {
            if ($request->method() === 'DELETE') {
                return Http::response(['error' => 'Gateway error'], 502);
            }

            return Http::response([
                'uuid' => $encUuid,
                'voided' => false,
            ], 200);
        },
    ]);

    // Update harus gagal 503 dan nilai lama (122/78) tetap utuh karena GET memastikan Encounter remote masih aktif
    $this->patchJson("/api/health-records/{$healthRecordId}", [
        'systolic' => 140,
        'diastolic' => 95,
    ])->assertStatus(503);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusSynced);
    $this->getJson("/api/health-records/{$healthRecordId}")
        ->assertOk()
        ->assertJsonPath('data.systolic', 122)
        ->assertJsonPath('data.diastolic', 78);

    // Delete harus gagal 503 dan record lokal tidak terhapus
    $this->deleteJson("/api/health-records/{$healthRecordId}")
        ->assertStatus(503);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusSynced);
    $this->getJson("/api/health-records/{$healthRecordId}")->assertOk();
});

test('Encounter payload validation enforces location_uuid, provider_uuid/encounter_role_uuid pair, blocks using patient as provider, and requires confirmed observation_uuids', function () {
    $config = hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000906';
    $personUuid = '66000000-0000-4000-8000-000000000906';
    $sysProviderUuid = '11111111-2222-4333-8444-555555555555';
    $unknownRoleUuid = 'a0b03050-c99b-11e0-9572-0800200c9a66';
    $user = hybridLinkedUser($patientUuid);
    OpenmrsPatientLink::query()->where('user_id', $user->user_id)->update(['person_uuid' => $personUuid]);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'height' => 165,
        'weight' => 60,
        'recorded_at' => '2026-11-25T16:00:00+07:00',
    ])->assertCreated();

    $sync = ClinicalRecordSync::query()->where('health_record_id', $resp->json('data.health_record_id'))->firstOrFail();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/session*' => Http::response([
            'authenticated' => true,
            'currentProvider' => null,
        ], 200),
        'openmrs.example.com/ws/rest/v1/encounterrole*' => Http::response([
            'results' => [
                ['uuid' => $unknownRoleUuid, 'display' => 'Unknown', 'retired' => false],
            ],
        ], 200),
        'openmrs.example.com/ws/rest/v1/provider/'.$sysProviderUuid.'*' => Http::response([
            'uuid' => $sysProviderUuid,
            'identifier' => 'SELF-SERVICE-SYSTEM',
            'retired' => false,
        ], 200),
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => Http::response([
            'uuid' => '88000000-0000-4000-8000-000000000906',
            'obs' => [
                // Hanya mengembalikan Height tanpa Weight -> belum boleh dianggap synced!
                [
                    'uuid' => '99000000-0000-4000-8000-000000000961',
                    'concept' => ['uuid' => '5090AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                    'value' => 165.0,
                ],
            ],
        ], 201),
    ]);

    // 1. Jika require_provider=true tetapi provider_uuid/encounter_role_uuid kosong, gagal konfigurasi sebelum HTTP request
    config([
        'services.openmrs.vital_signs.require_provider' => true,
        'services.openmrs.vital_signs.provider_uuid' => null,
        'services.openmrs.vital_signs.encounter_role_uuid' => null,
    ]);

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusFailed)
        ->and($sync->last_error_code)->toBe('vital_signs_config_incomplete');
    Http::assertNothingSent();

    // 2. Jika provider_uuid diisi sama dengan patient_uuid atau person_uuid pasien, ditolak dengan vital_signs_provider_invalid
    config([
        'services.openmrs.vital_signs.require_provider' => true,
        'services.openmrs.vital_signs.provider_uuid' => $patientUuid,
        'services.openmrs.vital_signs.encounter_role_uuid' => '22222222-3333-4444-8555-666666666666',
    ]);
    $sync->forceFill(['sync_status' => ClinicalRecordSync::StatusPending, 'last_error_code' => null])->save();

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusFailed)
        ->and($sync->last_error_code)->toBe('vital_signs_provider_invalid');
    Http::assertNothingSent();

    // 3. Jika response HTTP 201 memiliki encounter_uuid tetapi observation_uuids tidak lengkap, jangan tandai synced
    config([
        'services.openmrs.vital_signs.require_provider' => true,
        'services.openmrs.vital_signs.provider_uuid' => $sysProviderUuid,
        'services.openmrs.vital_signs.encounter_role_uuid' => $unknownRoleUuid,
    ]);
    $sync->forceFill(['sync_status' => ClinicalRecordSync::StatusPending, 'last_error_code' => null])->save();

    $metadataCheck = app(OpenMrsVitalSignsService::class)->verifyEncounterProviderMetadata($config);
    expect($metadataCheck['session_checked'])->toBeTrue()
        ->and($metadataCheck['integration_account_has_provider'])->toBeFalse()
        ->and($metadataCheck['roles_accessible'])->toBeTrue()
        ->and($metadataCheck['configured_role_valid'])->toBeTrue()
        ->and($metadataCheck['configured_provider_valid'])->toBeTrue();

    app()->call([new SyncClinicalMeasurementsJob($sync->id), 'handle']);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($sync->last_error_code)->toBe('invalid_response')
        ->and($sync->synced_at)->toBeNull();
});

test('distributed transaction: when OpenMRS void succeeds but local PostgreSQL update fails, status is marked needs_reconciliation with old encounter_uuid preserved (never claiming synced)', function () {
    hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000907';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 120,
        'diastolic' => 80,
        'recorded_at' => '2026-11-25T17:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $sync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $oldEncUuid = '88000000-0000-4000-8000-000000000907';

    $sync->forceFill([
        'encounter_uuid' => $oldEncUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid.'*' => Http::response(null, 204),
    ]);

    // Simulasikan kegagalan PostgreSQL saat mengupdate HealthRecord lokal setelah OpenMRS berhasil void
    HealthRecord::updating(function () {
        throw new RuntimeException('Simulated PostgreSQL commit failure after remote void');
    });

    try {
        $this->patchJson("/api/health-records/{$healthRecordId}", [
            'systolic' => 130,
            'diastolic' => 85,
        ])->assertStatus(503)
            ->assertJsonPath('data.sync_status', ClinicalRecordSync::StatusNeedsReconciliation)
            ->assertJsonPath('data.encounter_uuid', $oldEncUuid);
    } finally {
        HealthRecord::flushEventListeners();
    }

    $sync->refresh();
    // Tidak boleh mengklaim data lama masih synced di OpenMRS!
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($sync->last_error_code)->toBe('local_commit_failed_after_void')
        ->and($sync->encounter_uuid)->toBe($oldEncUuid)
        ->and($sync->payload['_reconciliation']['remote_void_confirmed'] ?? false)->toBeTrue()
        ->and($sync->payload['_reconciliation']['target_attributes']['systolic'] ?? null)->toBe(130);
});

test('distributed transaction: when new revision job fails to enter queue after remote void, revision sync record is marked needs_reconciliation (queue_dispatch_failed) and recovers without duplicate Encounter', function () {
    $config = hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000908';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 118,
        'diastolic' => 76,
        'recorded_at' => '2026-11-25T18:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $oldSync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $oldEncUuid = '88000000-0000-4000-8000-000000000908';

    $oldSync->forceFill([
        'encounter_uuid' => $oldEncUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    // Simulasikan kegagalan queue driver saat men-dispatch job revisi baru
    Queue::swap(new class
    {
        public function connection($name = null)
        {
            return $this;
        }

        public function push($job, $data = '', $queue = null)
        {
            throw new RuntimeException('Queue broker unavailable');
        }

        public function pushOn($queue, $job, $data = '')
        {
            throw new RuntimeException('Queue broker unavailable');
        }
    });

    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid.'*' => Http::response(null, 204),
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response(['results' => []], 200),
    ]);

    $this->patchJson("/api/health-records/{$healthRecordId}", [
        'systolic' => 132,
        'diastolic' => 86,
    ])->assertOk();

    $oldSync->refresh();
    expect($oldSync->sync_status)->toBe(ClinicalRecordSync::StatusVoided)
        ->and($oldSync->encounter_uuid)->toBe($oldEncUuid);

    $revSync = ClinicalRecordSync::query()
        ->where('health_record_id', $healthRecordId)
        ->where('id', '!=', $oldSync->id)
        ->firstOrFail();

    expect($revSync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($revSync->last_error_code)->toBe('queue_dispatch_failed');

    // Pulihkan Queue dan jalankan rekonsiliasi GET-first (tanpa auto-POST membabi buta)
    Queue::fake();
    $vitalService = app(OpenMrsVitalSignsService::class);
    $outcome = $vitalService->reconcileClinicalRecordSync($revSync->id, $config, dispatchIfAbsent: true);

    expect($outcome)->toBe('requeued_pending');
    $revSync->refresh();
    expect($revSync->sync_status)->toBe(ClinicalRecordSync::StatusPending)
        ->and($revSync->last_error_code)->toBeNull();
    Queue::assertPushed(SyncClinicalMeasurementsJob::class, fn (SyncClinicalMeasurementsJob $job) => $job->syncId === $revSync->id);
});

test('distributed transaction: reconciliation after app crash or void timeout recovers local state via GET without creating duplicate Encounters', function () {
    $config = hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000909';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 120,
        'diastolic' => 80,
        'recorded_at' => '2026-11-25T19:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $healthRecord = HealthRecord::query()->findOrFail($healthRecordId);
    $oldSync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $oldEncUuid = '88000000-0000-4000-8000-000000000909';
    $newEncUuid = '88000000-0000-4000-8000-000000000910';

    $oldSync->forceFill([
        'encounter_uuid' => $oldEncUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    $vitalService = app(OpenMrsVitalSignsService::class);

    // Simulasikan kondisi tepat ketika aplikasi mengalami CRASH di antara proses void OpenMRS dan update lokal:
    // Tahap 1 (beginDistributedVoidIntent) sudah tertulis di DB, dan OpenMRS sebenarnya sudah mem-void Encounter lama.
    $revKey = $vitalService->nextRevisionIdempotencyKey($healthRecordId);
    $vitalService->beginDistributedVoidIntent(
        $oldSync,
        'update',
        OpenMrsVitalSignsService::DEFAULT_VOID_REASON_UPDATE,
        [
            'systolic' => 136,
            'diastolic' => 88,
            'warning_status' => 'ATTENTION',
            'warning_message' => 'Tekanan darah sedikit meningkat.',
        ],
        $revKey,
    );

    $oldSync->refresh();
    expect($oldSync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($oldSync->last_error_code)->toBe('void_in_progress')
        ->and($oldSync->encounter_uuid)->toBe($oldEncUuid);

    $postCalls = 0;
    Http::fake([
        // GET cek status void Encounter lama: mengonfirmasi OpenMRS sudah mem-void Encounter lama sebelum crash
        'openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid.'*' => Http::response([
            'uuid' => $oldEncUuid,
            'voided' => true,
        ], 200),
        // GET pencarian Encounter untuk revisi baru: Encounter baru ternyata sudah ada di OpenMRS -> rekonsiliasi TIDAK BOLEH mengirim POST duplikat!
        'openmrs.example.com/ws/rest/v1/encounter?*' => Http::response([
            'results' => [
                [
                    'uuid' => $oldEncUuid,
                    'voided' => true,
                    'encounterDatetime' => '2026-11-25T19:00:00.000+0700',
                    'obs' => [],
                ],
                [
                    'uuid' => $newEncUuid,
                    'voided' => false,
                    'encounterDatetime' => '2026-11-25T19:00:00.000+0700',
                    'obs' => [
                        [
                            'uuid' => '99000000-0000-4000-8000-000000000991',
                            'concept' => ['uuid' => '5085AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                            'value' => 136,
                        ],
                        [
                            'uuid' => '99000000-0000-4000-8000-000000000992',
                            'concept' => ['uuid' => '5086AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
                            'value' => 88,
                        ],
                    ],
                ],
            ],
        ], 200),
        'openmrs.example.com/ws/rest/v1/encounter' => function () use (&$postCalls) {
            $postCalls++;

            return Http::response(['uuid' => 'duplicate-enc'], 201);
        },
    ]);

    // Jalankan recovery setelah crash
    $result = $vitalService->reconcileClinicalRecordSync($oldSync->id, $config, dispatchIfAbsent: true);
    expect($result)->toBe('reconciled_updated');

    // Pemanggilan recovery berulang bersifat idempotent dan tidak membuat baris revisi ataupun Encounter duplikat
    $secondResult = $vitalService->reconcileClinicalRecordSync($oldSync->id, $config, dispatchIfAbsent: true);
    expect($secondResult)->toBe('skipped');

    $oldSync->refresh();
    $healthRecord->refresh();
    expect($oldSync->sync_status)->toBe(ClinicalRecordSync::StatusVoided)
        ->and($oldSync->encounter_uuid)->toBe($oldEncUuid)
        ->and($healthRecord->systolic)->toBe(136)
        ->and($healthRecord->diastolic)->toBe(88)
        ->and($postCalls)->toBe(0);

    $revisions = ClinicalRecordSync::query()
        ->where('health_record_id', $healthRecordId)
        ->where('id', '!=', $oldSync->id)
        ->get();

    expect($revisions)->toHaveCount(1)
        ->and($revisions[0]->idempotency_key)->toBe($revKey)
        ->and($revisions[0]->sync_status)->toBe(ClinicalRecordSync::StatusSynced)
        ->and($revisions[0]->encounter_uuid)->toBe($newEncUuid);
});

test('migration compatibility: required hybrid tables and person_uuid column exist and additive person_uuid migration is idempotent', function () {
    expect(Schema::hasTable('openmrs_patient_links'))->toBeTrue()
        ->and(Schema::hasColumn('openmrs_patient_links', 'person_uuid'))->toBeTrue()
        ->and(Schema::hasTable('clinical_record_syncs'))->toBeTrue()
        ->and(Schema::hasTable('calorie_estimations'))->toBeTrue();

    // Menjalankan up() ulang pada migrasi penambahan person_uuid ketika kolom sudah ada harus aman (idempotent no-op)
    $migration = require base_path('database/migrations/2026_11_26_150000_add_person_uuid_to_openmrs_patient_links_table.php');
    $migration->up();

    expect(Schema::hasColumn('openmrs_patient_links', 'person_uuid'))->toBeTrue();
});

test('distributed transaction: request timeout after OpenMRS actually voided the Encounter marks needs_reconciliation cleanly and recovers without re-voiding or duplicating Encounters', function () {
    $config = hybridOpenMrsConfig();
    $patientUuid = '77000000-0000-4000-8000-000000000910';
    $user = hybridLinkedUser($patientUuid);
    Sanctum::actingAs($user);

    Queue::fake();
    $resp = $this->postJson('/api/health-records', [
        'systolic' => 124,
        'diastolic' => 82,
        'recorded_at' => '2026-11-25T20:00:00+07:00',
    ])->assertCreated();

    $healthRecordId = (int) $resp->json('data.health_record_id');
    $sync = ClinicalRecordSync::query()->where('health_record_id', $healthRecordId)->firstOrFail();
    $oldEncUuid = '88000000-0000-4000-8000-000000000911';

    $sync->forceFill([
        'encounter_uuid' => $oldEncUuid,
        'sync_status' => ClinicalRecordSync::StatusSynced,
        'synced_at' => now(),
    ])->save();

    $attemptPhase = 'timeout';
    Http::fake([
        'openmrs.example.com/ws/rest/v1/encounter/'.$oldEncUuid.'*' => function (Request $request) use (&$attemptPhase, $oldEncUuid) {
            if ($attemptPhase === 'timeout') {
                // Simulasikan timeout saat DELETE DAN timeout saat immediate GET status check
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            if ($request->method() === 'GET') {
                return Http::response([
                    'uuid' => $oldEncUuid,
                    'voided' => true,
                ], 200);
            }

            return Http::response(['error' => 'Should not re-void already voided encounter'], 500);
        },
    ]);

    $this->deleteJson("/api/health-records/{$healthRecordId}")
        ->assertStatus(503)
        ->assertJsonPath('data.sync_status', ClinicalRecordSync::StatusNeedsReconciliation)
        ->assertJsonPath('data.encounter_uuid', $oldEncUuid);

    $sync->refresh();
    expect($sync->sync_status)->toBe(ClinicalRecordSync::StatusNeedsReconciliation)
        ->and($sync->last_error_code)->toBe('void_timeout_needs_reconciliation')
        ->and($sync->encounter_uuid)->toBe($oldEncUuid);
    expect(HealthRecord::query()->find($healthRecordId))->not->toBeNull();

    // Saat OpenMRS kembali online, recovery memeriksa via GET (`voided === true`), tidak mengirim DELETE/POST ulang,
    // dan menuntaskan penghapusan lokal serta menjaga audit trail `voided`.
    $attemptPhase = 'recovered';
    $vitalService = app(OpenMrsVitalSignsService::class);
    $outcome = $vitalService->reconcileClinicalRecordSync($sync->id, $config);

    $sync->refresh();
    expect($outcome)->toBe('reconciled_voided')
        ->and($sync->sync_status)->toBe(ClinicalRecordSync::StatusVoided)
        ->and($sync->encounter_uuid)->toBe($oldEncUuid)
        ->and(HealthRecord::query()->find($healthRecordId))->toBeNull();
});
