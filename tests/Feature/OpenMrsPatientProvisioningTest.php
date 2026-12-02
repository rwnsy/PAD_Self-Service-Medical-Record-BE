<?php

use App\Jobs\ProvisionOpenMrsPatientJob;
use App\Models\IntegrationLog;
use App\Models\OpenmrsConfig;
use App\Models\OpenmrsPatientLink;
use App\Models\Role;
use App\Models\User;
use App\Services\OpenMrsPatientService;
use App\Services\OpenMrsService;
use App\Services\PatientProvisioningService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
        'services.openmrs.patient_provisioning.identifier_type_uuid' => '05a29f94-c0ed-11e2-94be-8c13b969e334',
        'services.openmrs.patient_provisioning.identifier_location_uuid' => '8d6c993e-c2cc-11de-8d13-0010c6dffd0f',
        'services.openmrs.patient_provisioning.identifier_prefix' => 'MR',
        'services.openmrs.patient_provisioning.identifier_check_digit' => 'luhn_mod30',
        'services.openmrs.patient_provisioning.queue' => 'default',
    ]);
});

function provisionTestUser(array $attrs = []): User
{
    $role = Role::query()->firstOrCreate(['role_name' => 'USER']);

    return User::factory()->for($role, 'role')->create($attrs);
}

function provisionOpenMrsConfig(
    string $url = 'http://openmrs.example.com',
    string $credential = '{"username":"admin","password":"secret-password"}',
): OpenmrsConfig {
    return OpenmrsConfig::create([
        'endpoint_url' => $url,
        'credential' => $credential,
        'is_active' => true,
        'updated_by' => null,
    ]);
}

// =========================================================================
// 1. REGISTRATION LIFECYCLE
// =========================================================================

test('register creates laravel user and initializes patient link as awaiting_profile without calling OpenMRS', function () {
    Mail::fake();
    Queue::fake();

    $response = $this->postJson('/api/register', [
        'name' => 'Budi Santoso',
        'email' => 'budi.provision@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $response->assertStatus(202)
        ->assertExactJson([
            'success' => true,
            'message' => 'Registration started. Check your email for the verification code.',
            'data' => [
                'email' => 'budi.provision@example.com',
            ],
        ]);

    $user = User::query()->where('email', 'budi.provision@example.com')->firstOrFail();
    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first();

    expect($link)->not->toBeNull()
        ->and($link->status)->toBe(OpenmrsPatientLink::StatusAwaitingProfile)
        ->and($link->link_source)->toBe(OpenmrsPatientLink::SourceSelfCreated)
        ->and($link->patient_uuid)->toBeNull()
        ->and($link->patient_identifier)->toBeNull()
        ->and($link->verified_at)->toBeNull()
        ->and($link->verified_by)->toBeNull();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('registration does not fail when OpenMRS is unreachable or not configured', function () {
    Mail::fake();
    Queue::fake();
    OpenmrsConfig::query()->delete();
    Http::fake([
        '*' => fn () => throw new ConnectionException('OpenMRS down'),
    ]);

    $this->postJson('/api/register', [
        'name' => 'Siti Rahma',
        'email' => 'siti.offline@example.com',
        'password' => 'Password123!',
    ])->assertStatus(202);

    $user = User::query()->where('email', 'siti.offline@example.com')->first();
    expect($user)->not->toBeNull();
    Http::assertNothingSent();
});

test('initializing patient link multiple times for registered user does not create duplicate mapping or job', function () {
    Queue::fake();
    $user = provisionTestUser([
        'name' => 'Andi Wijaya',
        'gender' => null,
        'date_of_birth' => null,
    ]);

    $service = app(PatientProvisioningService::class);
    $first = $service->initializeForRegisteredUser($user);
    $second = $service->initializeForRegisteredUser($user);

    expect($first->id)->toBe($second->id)
        ->and(OpenmrsPatientLink::query()->where('user_id', $user->user_id)->count())->toBe(1);

    Queue::assertNothingPushed();
});

// =========================================================================
// 2. PROFILE COMPLETION LIFECYCLE
// =========================================================================

test('incomplete profile update keeps status awaiting_profile and does not dispatch provisioning job', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Dewi Lestari',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => now(),
    ]);

    Sanctum::actingAs($user);

    // Hanya mengisi gender, date_of_birth masih kosong
    $this->patchJson('/api/profile', [
        'gender' => 'FEMALE',
    ])->assertOk()
        ->assertJsonPath('success', true);

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusAwaitingProfile);

    Queue::assertNothingPushed();
});

test('complete demographic profile without consent transitions to awaiting_consent and does not dispatch job', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Rina Kartika',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => null,
    ]);

    Sanctum::actingAs($user);

    $this->patchJson('/api/profile', [
        'gender' => 'FEMALE',
        'date_of_birth' => '1997-04-15',
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonMissingPath('data.openmrs_consent_at');

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusAwaitingConsent)
        ->and($link->patient_uuid)->toBeNull();

    Queue::assertNothingPushed();
});

test('complete demographic profile with consent schedules provisioning job and preserves Android profile response contract', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Dimas Prakoso',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => now(),
    ]);

    Sanctum::actingAs($user);

    $response = $this->patchJson('/api/profile', [
        'name' => 'Dimas Prakoso',
        'gender' => 'MALE',
        'date_of_birth' => '1994-08-20',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Profile updated successfully.')
        ->assertJsonPath('data.user_id', $user->user_id)
        ->assertJsonPath('data.name', 'Dimas Prakoso')
        ->assertJsonPath('data.gender', 'MALE')
        ->assertJsonPath('data.date_of_birth', '1994-08-20')
        ->assertJsonMissingPath('data.nik')
        ->assertJsonMissingPath('data.openmrs_consent_at');

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusPending)
        ->and($link->patient_identifier)->not->toBeNull()
        ->and($link->link_source)->toBe(OpenmrsPatientLink::SourceSelfCreated);

    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, function (ProvisionOpenMrsPatientJob $job) use ($user) {
        return $job->userId === $user->user_id;
    });
});

test('repeated profile updates while pending or provisioning do not dispatch duplicate jobs', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Agus Salim',
        'gender' => 'MALE',
        'date_of_birth' => '1990-01-10',
        'openmrs_consent_at' => now(),
    ]);

    Sanctum::actingAs($user);

    $this->patchJson('/api/profile', ['name' => 'Agus Salim Pertama'])->assertOk();
    $this->patchJson('/api/profile', ['name' => 'Agus Salim Kedua'])->assertOk();
    $this->patchJson('/api/profile', ['name' => 'Agus Salim Ketiga'])->assertOk();

    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, 1);
});

test('already linked user updating profile does not trigger second provisioning', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Maya Sari',
        'gender' => 'FEMALE',
        'date_of_birth' => '1992-05-12',
        'openmrs_consent_at' => now(),
    ]);

    OpenmrsPatientLink::factory()->linked()->create([
        'user_id' => $user->user_id,
    ]);

    Sanctum::actingAs($user);

    $this->patchJson('/api/profile', [
        'name' => 'Maya Sari Updated',
    ])->assertOk();

    Queue::assertNothingPushed();
});

test('existing legacy users are not bulk-provisioned automatically when another user updates profile', function () {
    Queue::fake();

    $legacyUser1 = provisionTestUser([
        'name' => 'Legacy One',
        'gender' => 'MALE',
        'date_of_birth' => '1985-03-03',
        'openmrs_consent_at' => now(),
    ]);
    $legacyUser2 = provisionTestUser([
        'name' => 'Legacy Two',
        'gender' => 'FEMALE',
        'date_of_birth' => '1988-07-07',
        'openmrs_consent_at' => now(),
    ]);

    $activeUser = provisionTestUser([
        'name' => 'Active User',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => now(),
    ]);

    Sanctum::actingAs($activeUser);

    $this->patchJson('/api/profile', [
        'gender' => 'MALE',
        'date_of_birth' => '1999-09-09',
    ])->assertOk();

    expect(OpenmrsPatientLink::query()->where('user_id', $legacyUser1->user_id)->exists())->toBeFalse()
        ->and(OpenmrsPatientLink::query()->where('user_id', $legacyUser2->user_id)->exists())->toBeFalse()
        ->and(OpenmrsPatientLink::query()->where('user_id', $activeUser->user_id)->exists())->toBeTrue();

    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, 1);
});

// =========================================================================
// 3. OPENMRS PATIENT SERVICE & PAYLOAD / ERROR HANDLING
// =========================================================================

test('OpenMrsPatientService sends valid POST payload to /ws/rest/v1/patient and extracts patient UUID without leaking NIK or password', function () {
    $config = provisionOpenMrsConfig();
    $user = provisionTestUser([
        'name' => 'Siti Aminah Putri',
        'gender' => 'FEMALE',
        'date_of_birth' => '1999-01-15',
        'nik' => '3201010101010001',
        'nik_hash' => User::hashNik('3201010101010001'),
        'phone' => '081234567890',
    ]);

    $createdUuid = '77000000-0000-4000-8000-000000000099';

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient' => Http::response([
            'uuid' => $createdUuid,
            'display' => 'MR000001Y - Siti Aminah Putri',
            'identifiers' => [
                ['identifier' => 'MR000001Y'],
            ],
        ], 201),
    ]);

    $service = app(OpenMrsPatientService::class);
    $identifier = $service->generateIdentifier(1);
    $result = $service->createPatient($config, $user, $identifier);

    expect($result['uuid'])->toBe($createdUuid);

    Http::assertSent(function (Request $request) use ($identifier) {
        $body = $request->data();
        $rawBody = $request->body();

        return $request->method() === 'POST'
            && $request->url() === 'http://openmrs.example.com/ws/rest/v1/patient'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('admin:secret-password'))
            && ($body['person']['names'][0]['givenName'] ?? null) === 'Siti Aminah'
            && ($body['person']['names'][0]['familyName'] ?? null) === 'Putri'
            && ($body['person']['gender'] ?? null) === 'F'
            && ($body['person']['birthdate'] ?? null) === '1999-01-15'
            && ($body['identifiers'][0]['identifier'] ?? null) === $identifier
            && ($body['identifiers'][0]['identifierType'] ?? null) === '05a29f94-c0ed-11e2-94be-8c13b969e334'
            && ($body['identifiers'][0]['location'] ?? null) === '8d6c993e-c2cc-11de-8d13-0010c6dffd0f'
            && ($body['identifiers'][0]['preferred'] ?? null) === true
            && ! str_contains($rawBody, '3201010101010001')
            && ! str_contains($rawBody, '081234567890')
            && ! str_contains($rawBody, 'secret-password');
    });
});

test('OpenMrsPatientService generates deterministic Luhn Mod-30 and Luhn Mod-10 identifiers', function () {
    $service = app(OpenMrsPatientService::class);

    config([
        'services.openmrs.patient_provisioning.identifier_prefix' => 'MR',
        'services.openmrs.patient_provisioning.identifier_check_digit' => 'luhn_mod30',
    ]);
    $id1 = $service->generateIdentifier(1);
    $id1Again = $service->generateIdentifier(1);
    $id2 = $service->generateIdentifier(2);

    expect($id1)->toBe($id1Again)
        ->and($id1)->not->toBe($id2)
        ->and($id1)->toMatch('/^MR000001[0-9ACDEFGHJKLMNPRTUVWXY]$/');

    config([
        'services.openmrs.patient_provisioning.identifier_prefix' => '10',
        'services.openmrs.patient_provisioning.identifier_check_digit' => 'luhn',
    ]);
    $mod10 = $service->generateIdentifier(42);
    expect($mod10)->toMatch('/^10000042\d$/');
});

test('OpenMrsPatientService maps HTTP 401, 403, 422, 500, timeout, invalid JSON, and missing UUID safely', function (
    Closure $fakeResponse,
    string $expectedErrorCode,
) {
    $config = provisionOpenMrsConfig('http://openmrs.example.com', '{"username":"admin","password":"TopSecretPassword!"}');
    $user = provisionTestUser([
        'name' => 'Ahmad Fauzi',
        'gender' => 'MALE',
        'date_of_birth' => '1991-11-11',
        'nik' => '3201019999888877',
        'nik_hash' => User::hashNik('3201019999888877'),
    ]);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient' => $fakeResponse,
    ]);

    $service = app(OpenMrsPatientService::class);

    try {
        $service->createPatient($config, $user, 'MR000001Y');
        $this->fail('Expected RuntimeException was not thrown.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe($expectedErrorCode)
            ->and($e->getMessage())->not->toContain('TopSecretPassword!')
            ->and($e->getMessage())->not->toContain('3201019999888877')
            ->and($e->getMessage())->not->toContain('Ahmad Fauzi');
    }
})->with([
    'HTTP 401' => [fn () => Http::response(['error' => ['message' => 'Unauthorized']], 401), 'http_401'],
    'HTTP 403' => [fn () => Http::response(['error' => ['message' => 'Forbidden']], 403), 'http_403'],
    'HTTP 422' => [fn () => Http::response(['error' => ['message' => 'Validation failed']], 422), 'http_422'],
    'HTTP 500' => [fn () => Http::response(['error' => ['message' => 'Server error']], 500), 'http_500'],
    'Timeout / ConnectionException' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'connection_failed'],
    'Invalid JSON' => [fn () => Http::response('<html>Bad Gateway</html>', 200, ['Content-Type' => 'text/html']), 'invalid_response'],
    'Response without UUID' => [fn () => Http::response(['display' => 'Patient without uuid'], 201), 'invalid_response'],
]);

test('OpenMrsService read-only GET still requires results array while POST handles single resource response', function () {
    $config = provisionOpenMrsConfig();
    $user = provisionTestUser([
        'name' => 'Rudi Hartono',
        'gender' => 'MALE',
        'date_of_birth' => '1993-02-02',
        'nik' => '3201011234567890',
        'nik_hash' => User::hashNik('3201011234567890'),
    ]);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response([
            'uuid' => '77000000-0000-4000-8000-000000000001',
        ], 200),
    ]);

    // OpenMrsService::findPatientUuid (GET list) harus tetap menolak response tanpa key `results`
    expect(fn () => app(OpenMrsService::class)->findPatientUuid($config, $user))
        ->toThrow(RuntimeException::class, 'invalid_response');
});

// =========================================================================
// 4. PATIENT MAPPING, DUPLICATE PREVENTION, RECONCILIATION & LOGGING
// =========================================================================

test('user can only have one mapping and patient_uuid cannot be shared by two users', function () {
    $user1 = provisionTestUser();
    $user2 = provisionTestUser();
    $sharedUuid = '77000000-0000-4000-8000-000000000123';

    OpenmrsPatientLink::query()->create([
        'user_id' => $user1->user_id,
        'patient_uuid' => $sharedUuid,
        'patient_identifier' => 'MR000001Y',
        'status' => OpenmrsPatientLink::StatusLinked,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]);

    // Unique user_id constraint
    expect(fn () => OpenmrsPatientLink::query()->create([
        'user_id' => $user1->user_id,
        'status' => OpenmrsPatientLink::StatusAwaitingProfile,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]))->toThrow(QueryException::class);

    // Unique patient_uuid constraint
    expect(fn () => OpenmrsPatientLink::query()->create([
        'user_id' => $user2->user_id,
        'patient_uuid' => $sharedUuid,
        'status' => OpenmrsPatientLink::StatusLinked,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]))->toThrow(QueryException::class);
});

test('ProvisionOpenMrsPatientJob transitions pending -> linked on success and never leaks PHI or credentials to integration_logs', function () {
    provisionOpenMrsConfig('http://openmrs.example.com', '{"username":"admin","password":"UltraSecretPassword99"}');

    $user = provisionTestUser([
        'name' => 'Nadia Vega',
        'gender' => 'FEMALE',
        'date_of_birth' => '1996-06-16',
        'nik' => '3201015555666677',
        'nik_hash' => User::hashNik('3201015555666677'),
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);
    $expectedIdentifier = $link->patient_identifier;
    $createdUuid = '77000000-0000-4000-8000-000000000777';

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/patient' => Http::response([
            'uuid' => $createdUuid,
        ], 201),
    ]);

    $job = new ProvisionOpenMrsPatientJob($user->user_id);
    app()->call([$job, 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link->patient_uuid)->toBe($createdUuid)
        ->and($link->patient_identifier)->toBe($expectedIdentifier)
        ->and($link->attempt_count)->toBe(1)
        ->and($link->verified_at)->toBeNull()
        ->and($link->verified_by)->toBeNull()
        ->and($link->last_error_code)->toBeNull();

    $log = IntegrationLog::query()
        ->where('user_id', $user->user_id)
        ->where('operation', 'patient_provision')
        ->latest('log_id')
        ->firstOrFail();

    expect($log->status)->toBe('SUCCESS')
        ->and($log->error_message)->toBeNull()
        ->and($log->request_data)->toBeNull()
        ->and($log->response_data)->toBeNull();

    $serializedLog = json_encode($log->getAttributes());
    expect($serializedLog)->not->toContain('UltraSecretPassword99')
        ->and($serializedLog)->not->toContain('3201015555666677')
        ->and($serializedLog)->not->toContain('Nadia Vega');
});

test('POST timeout triggers GET reconciliation by identifier and links patient if created on server', function () {
    provisionOpenMrsConfig();

    $user = provisionTestUser([
        'name' => 'Hendra Gunawan',
        'gender' => 'MALE',
        'date_of_birth' => '1989-12-01',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);
    $identifier = (string) $link->patient_identifier;
    $reconciledUuid = '77000000-0000-4000-8000-000000000888';

    $getCallCount = 0;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => function () use (&$getCallCount, $reconciledUuid, $identifier) {
            $getCallCount++;
            // Panggilan 1 (pre-flight): belum ada; Panggilan 2 (setelah POST timeout): sudah terbuat di OpenMRS
            if ($getCallCount === 1) {
                return Http::response(['results' => []], 200);
            }

            return Http::response([
                'results' => [
                    [
                        'uuid' => $reconciledUuid,
                        'identifiers' => [
                            ['identifier' => $identifier, 'voided' => false],
                        ],
                    ],
                ],
            ], 200);
        },
        'openmrs.example.com/ws/rest/v1/patient' => fn () => throw new ConnectionException('Operation timed out after 15000 ms'),
    ]);

    $job = new ProvisionOpenMrsPatientJob($user->user_id);
    app()->call([$job, 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link->patient_uuid)->toBe($reconciledUuid);
});

test('POST timeout when reconciliation cannot confirm outcome sets status to needs_reconciliation and blocks second POST retry', function () {
    provisionOpenMrsConfig();

    $user = provisionTestUser([
        'name' => 'Tono Sudarsono',
        'gender' => 'MALE',
        'date_of_birth' => '1995-03-21',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);

    $postCount = 0;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/patient' => function () use (&$postCount) {
            $postCount++;
            throw new ConnectionException('Read timed out');
        },
    ]);

    $job = new ProvisionOpenMrsPatientJob($user->user_id);
    app()->call([$job, 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusNeedsReconciliation)
        ->and($link->patient_uuid)->toBeNull()
        ->and($link->last_error_code)->toBe('connection_failed')
        ->and($postCount)->toBe(1);

    // Jika Job dijalankan lagi atau user update profil saat status needs_reconciliation, TIDAK BOLEH mengirim POST kedua
    app()->call([$job, 'handle']);
    app(PatientProvisioningService::class)->evaluateAndSchedule($user);

    expect($postCount)->toBe(1)
        ->and($link->fresh()->status)->toBe(OpenmrsPatientLink::StatusNeedsReconciliation);
});

test('definitive remote failure (HTTP 401/403/422) sets status to failed and never marks linked', function () {
    provisionOpenMrsConfig();

    $user = provisionTestUser([
        'name' => 'Farhan Akbar',
        'gender' => 'MALE',
        'date_of_birth' => '1998-10-10',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/patient' => Http::response(['error' => ['message' => 'Invalid payload']], 422),
    ]);

    $job = new ProvisionOpenMrsPatientJob($user->user_id);
    app()->call([$job, 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link->patient_uuid)->toBeNull()
        ->and($link->last_error_code)->toBe('http_422');
});

test('concurrent or duplicate job execution only sends one POST request', function () {
    provisionOpenMrsConfig();

    $user = provisionTestUser([
        'name' => 'Lestari Putri',
        'gender' => 'FEMALE',
        'date_of_birth' => '1997-07-07',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    app(PatientProvisioningService::class)->evaluateAndSchedule($user);

    $postCount = 0;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/patient' => function () use (&$postCount) {
            $postCount++;

            return Http::response([
                'uuid' => '77000000-0000-4000-8000-000000000555',
            ], 201);
        },
    ]);

    $job1 = new ProvisionOpenMrsPatientJob($user->user_id);
    $job2 = new ProvisionOpenMrsPatientJob($user->user_id);

    app()->call([$job1, 'handle']);
    app()->call([$job2, 'handle']);

    expect($postCount)->toBe(1)
        ->and(OpenmrsPatientLink::query()->where('user_id', $user->user_id)->value('status'))
        ->toBe(OpenmrsPatientLink::StatusLinked);
});

test('remote POST is blocked when provisioning is disabled or identifier_type_uuid is not configured', function () {
    provisionOpenMrsConfig();
    config(['services.openmrs.patient_provisioning.enabled' => false]);

    $user = provisionTestUser([
        'name' => 'Bayu Pratama',
        'gender' => 'MALE',
        'date_of_birth' => '1993-04-04',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);

    $job = new ProvisionOpenMrsPatientJob($user->user_id);
    app()->call([$job, 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link->last_error_code)->toBe(OpenMrsPatientService::ERROR_NOT_ENABLED)
        ->and($link->patient_uuid)->toBeNull();

    Http::assertNothingSent();
});

test('remote POST is blocked when identifier_type_uuid is invalid or OpenMRS active config is missing', function () {
    // Kasus 1: identifier_type_uuid bukan UUID valid
    provisionOpenMrsConfig();
    config(['services.openmrs.patient_provisioning.identifier_type_uuid' => 'not-a-valid-uuid']);

    $user1 = provisionTestUser([
        'name' => 'Rizky Pratama',
        'gender' => 'MALE',
        'date_of_birth' => '1993-04-04',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link1 = app(PatientProvisioningService::class)->evaluateAndSchedule($user1);
    app()->call([new ProvisionOpenMrsPatientJob($user1->user_id), 'handle']);

    $link1->refresh();
    expect($link1->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link1->last_error_code)->toBe(OpenMrsPatientService::ERROR_CONFIG_INCOMPLETE)
        ->and($link1->patient_uuid)->toBeNull();

    // Kasus 2: identifier_type_uuid valid, tetapi tidak ada konfigurasi OpenMRS aktif di database
    config(['services.openmrs.patient_provisioning.identifier_type_uuid' => '05a29f94-c0ed-11e2-94be-8c13b969e334']);
    OpenmrsConfig::query()->update(['is_active' => false]);

    $user2 = provisionTestUser([
        'name' => 'Dian Sastro',
        'gender' => 'FEMALE',
        'date_of_birth' => '1994-05-05',
        'openmrs_consent_at' => now(),
    ]);

    $link2 = app(PatientProvisioningService::class)->evaluateAndSchedule($user2);
    app()->call([new ProvisionOpenMrsPatientJob($user2->user_id), 'handle']);

    $link2->refresh();
    expect($link2->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link2->last_error_code)->toBe('openmrs_not_configured')
        ->and($link2->patient_uuid)->toBeNull();

    Http::assertNothingSent();
});

test('remote POST is blocked when identifier_location_uuid is empty or not a valid UUID and marks status failed with provisioning_config_incomplete', function () {
    provisionOpenMrsConfig();
    Queue::fake();

    // Kasus 1: identifier_location_uuid kosong ('')
    config(['services.openmrs.patient_provisioning.identifier_location_uuid' => '']);

    $user1 = provisionTestUser([
        'name' => 'ZZ Lokasi Kosong',
        'gender' => 'MALE',
        'date_of_birth' => '1991-03-15',
        'openmrs_consent_at' => now(),
    ]);

    $link1 = app(PatientProvisioningService::class)->evaluateAndSchedule($user1);
    app()->call([new ProvisionOpenMrsPatientJob($user1->user_id), 'handle']);

    $link1->refresh();
    expect($link1->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link1->last_error_code)->toBe(OpenMrsPatientService::ERROR_CONFIG_INCOMPLETE)
        ->and($link1->patient_uuid)->toBeNull();

    // Kasus 2: identifier_location_uuid bukan UUID valid
    config(['services.openmrs.patient_provisioning.identifier_location_uuid' => 'not-a-valid-location-uuid']);

    $user2 = provisionTestUser([
        'name' => 'ZZ Lokasi Invalid',
        'gender' => 'FEMALE',
        'date_of_birth' => '1992-07-20',
        'openmrs_consent_at' => now(),
    ]);

    $link2 = app(PatientProvisioningService::class)->evaluateAndSchedule($user2);
    app()->call([new ProvisionOpenMrsPatientJob($user2->user_id), 'handle']);

    $link2->refresh();
    expect($link2->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link2->last_error_code)->toBe(OpenMrsPatientService::ERROR_CONFIG_INCOMPLETE)
        ->and($link2->patient_uuid)->toBeNull();

    Http::assertNothingSent();
});

test('pre-flight reconciliation links existing OpenMRS patient by identifier without sending POST', function () {
    provisionOpenMrsConfig();

    $user = provisionTestUser([
        'name' => 'Bagus Setiawan',
        'gender' => 'MALE',
        'date_of_birth' => '1991-08-17',
        'openmrs_consent_at' => now(),
    ]);

    Queue::fake();
    $link = app(PatientProvisioningService::class)->evaluateAndSchedule($user);
    $identifier = (string) $link->patient_identifier;
    $existingUuid = '77000000-0000-4000-8000-000000000321';

    $postCalled = false;
    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response([
            'results' => [
                [
                    'uuid' => $existingUuid,
                    'identifiers' => [
                        ['identifier' => $identifier, 'voided' => false],
                    ],
                ],
            ],
        ], 200),
        'openmrs.example.com/ws/rest/v1/patient' => function () use (&$postCalled) {
            $postCalled = true;

            return Http::response([], 500);
        },
    ]);

    app()->call([new ProvisionOpenMrsPatientJob($user->user_id), 'handle']);

    $link->refresh();
    expect($postCalled)->toBeFalse()
        ->and($link->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link->patient_uuid)->toBe($existingUuid);
});

// =========================================================================
// 5. CONSENT FLOW & END-TO-END LIFECYCLE
// =========================================================================

test('explicit openmrs_consent true in profile request sets server timestamp, hides it from response, and schedules provisioning', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Citra Kirana',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => null,
    ]);

    Sanctum::actingAs($user);

    $before = now()->subSecond();

    $response = $this->patchJson('/api/profile', [
        'gender' => 'FEMALE',
        'date_of_birth' => '1996-02-14',
        'openmrs_consent' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonMissingPath('data.openmrs_consent_at')
        ->assertJsonMissingPath('data.openmrs_consent');

    $user->refresh();
    expect($user->openmrs_consent_at)->not->toBeNull()
        ->and($user->openmrs_consent_at->greaterThanOrEqualTo($before))->toBeTrue();

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusPending)
        ->and($link->patient_identifier)->not->toBeNull();

    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, 1);
});

test('profile update without openmrs_consent field preserves previously granted consent', function () {
    Queue::fake();

    $originalConsentTime = now()->subDays(3)->startOfSecond();
    $user = provisionTestUser([
        'name' => 'Eko Prasetyo',
        'gender' => null,
        'date_of_birth' => null,
        'openmrs_consent_at' => $originalConsentTime,
    ]);

    Sanctum::actingAs($user);

    // Update hanya nama, tanpa mengirim field openmrs_consent
    $this->patchJson('/api/profile', [
        'name' => 'Eko Prasetyo Baru',
    ])->assertOk();

    $user->refresh();
    expect($user->openmrs_consent_at)->not->toBeNull()
        ->and($user->openmrs_consent_at->equalTo($originalConsentTime))->toBeTrue();
});

test('openmrs_consent false does not trigger provisioning and revokes unlinked pending consent without deleting linked patient mapping', function () {
    Queue::fake();

    // Kasus 1: User belum linked, mengirim openmrs_consent = false
    $user1 = provisionTestUser([
        'name' => 'Fajar Nugroho',
        'gender' => 'MALE',
        'date_of_birth' => '1992-11-20',
        'openmrs_consent_at' => null,
    ]);

    Sanctum::actingAs($user1);

    $this->patchJson('/api/profile', [
        'openmrs_consent' => false,
    ])->assertOk();

    $link1 = OpenmrsPatientLink::query()->where('user_id', $user1->user_id)->firstOrFail();
    expect($user1->fresh()->openmrs_consent_at)->toBeNull()
        ->and($link1->status)->toBe(OpenmrsPatientLink::StatusAwaitingConsent);

    Queue::assertNothingPushed();

    // Kasus 2: User sudah berstatus pending (Job belum diambil worker), lalu mencabut consent (openmrs_consent = false)
    $user2 = provisionTestUser([
        'name' => 'Gita Savitri',
        'gender' => 'FEMALE',
        'date_of_birth' => '1993-08-10',
        'openmrs_consent_at' => now(),
    ]);
    $link2 = app(PatientProvisioningService::class)->evaluateAndSchedule($user2);
    expect($link2->status)->toBe(OpenmrsPatientLink::StatusPending);

    Sanctum::actingAs($user2);
    $this->patchJson('/api/profile', [
        'openmrs_consent' => false,
    ])->assertOk();

    expect($user2->fresh()->openmrs_consent_at)->toBeNull()
        ->and($link2->fresh()->status)->toBe(OpenmrsPatientLink::StatusAwaitingConsent);

    // Jika Job yang terlanjur di-dispatch dieksekusi oleh worker, Job tidak boleh memanggil OpenMRS
    Http::fake();
    app()->call([new ProvisionOpenMrsPatientJob($user2->user_id), 'handle']);
    Http::assertNothingSent();

    // Kasus 3: User sudah linked, lalu mencabut consent (openmrs_consent = false):
    // Mapping dan patient_uuid TIDAK BOLEH dihapus, dan TIDAK BOLEH ada DELETE/write ke OpenMRS
    $user3 = provisionTestUser([
        'name' => 'Hadi Wijaya',
        'gender' => 'MALE',
        'date_of_birth' => '1990-05-01',
        'openmrs_consent_at' => now(),
    ]);
    $linkedUuid = '77000000-0000-4000-8000-000000000999';
    $link3 = OpenmrsPatientLink::query()->create([
        'user_id' => $user3->user_id,
        'patient_uuid' => $linkedUuid,
        'patient_identifier' => 'MR000099Y',
        'status' => OpenmrsPatientLink::StatusLinked,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]);

    Sanctum::actingAs($user3);
    $this->patchJson('/api/profile', [
        'openmrs_consent' => false,
    ])->assertOk();

    $link3->refresh();
    expect($user3->fresh()->openmrs_consent_at)->toBeNull()
        ->and($link3->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link3->patient_uuid)->toBe($linkedUuid)
        ->and($link3->patient_identifier)->toBe('MR000099Y');

    Http::assertNothingSent();
});

test('user cannot spoof openmrs_consent_at timestamp or send non-boolean openmrs_consent', function () {
    Queue::fake();

    $user = provisionTestUser([
        'name' => 'Indra Lesmana',
        'gender' => 'MALE',
        'date_of_birth' => '1988-09-09',
        'openmrs_consent_at' => null,
    ]);

    Sanctum::actingAs($user);

    // Mencoba injeksi openmrs_consent_at secara langsung tanpa openmrs_consent: true
    $this->patchJson('/api/profile', [
        'name' => 'Indra Lesmana',
        'openmrs_consent_at' => '2020-01-01T00:00:00Z',
    ])->assertOk();

    expect($user->fresh()->openmrs_consent_at)->toBeNull();
    Queue::assertNothingPushed();

    // Mencoba mengirim non-boolean pada openmrs_consent (string timestamp, string "true", angka 1, null)
    foreach (['2026-11-26T00:00:00Z', 'yes', 'true', 1, '1', null] as $invalidConsent) {
        $this->patchJson('/api/profile', [
            'openmrs_consent' => $invalidConsent,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['openmrs_consent']);
    }

    expect($user->fresh()->openmrs_consent_at)->toBeNull();
});

test('Google Sign-In initializes patient link as awaiting_profile without calling OpenMRS and provisions after profile + consent', function () {
    Queue::fake();
    config(['services.google.id_token_audience' => 'test-google-client-id.apps.googleusercontent.com']);

    Http::fake([
        'oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'test-google-client-id.apps.googleusercontent.com',
            'sub' => 'google-sub-123456789',
            'email' => 'google.patient@example.com',
            'email_verified' => 'true',
            'name' => 'Kartika Putri',
            'exp' => (string) now()->addHour()->getTimestamp(),
        ], 200),
    ]);

    $loginResponse = $this->postJson('/api/auth/google', [
        'id_token' => 'fake-google-id-token',
    ]);

    $loginResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonMissingPath('data.user.openmrs_consent_at');

    $user = User::query()->where('email', 'google.patient@example.com')->firstOrFail();
    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->first();

    expect($link)->not->toBeNull()
        ->and($link->status)->toBe(OpenmrsPatientLink::StatusAwaitingProfile)
        ->and($user->openmrs_consent_at)->toBeNull();

    Queue::assertNothingPushed();

    // Lengkapi gender, date_of_birth, dan berikan consent
    Sanctum::actingAs($user);
    $this->patchJson('/api/profile', [
        'gender' => 'FEMALE',
        'date_of_birth' => '1997-12-12',
        'openmrs_consent' => true,
    ])->assertOk();

    expect($link->fresh()->status)->toBe(OpenmrsPatientLink::StatusPending);
    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, 1);
});

test('end-to-end flow: register -> complete profile + consent -> job provisions patient -> user fetches own medical records and cannot access other user patient link', function () {
    Mail::fake();
    provisionOpenMrsConfig();

    // 1. Register
    $this->postJson('/api/register', [
        'name' => 'pratama putra',
        'email' => 'e2e.patient@example.com',
        'password' => 'Password123!',
    ])->assertStatus(202);

    $user = User::query()->where('email', 'e2e.patient@example.com')->firstOrFail();
    $user->forceFill([
        'email_verified_at' => now(),
        'email_verification_pending' => false,
    ])->save();

    // 2. Complete profile + give consent
    Sanctum::actingAs($user);
    Queue::fake();

    $this->patchJson('/api/profile', [
        'name' => 'Pratama Putra',
        'gender' => 'MALE',
        'date_of_birth' => '1995-07-25',
        'openmrs_consent' => true,
    ])->assertOk();

    $link = OpenmrsPatientLink::query()->where('user_id', $user->user_id)->firstOrFail();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusPending);

    // 3. Queue worker executes ProvisionOpenMrsPatientJob
    $provisionedUuid = '77000000-0000-4000-8000-000000000444';
    $otherUserUuid = '77000000-0000-4000-8000-000000000999';

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
        'openmrs.example.com/ws/rest/v1/patient' => Http::response([
            'uuid' => $provisionedUuid,
        ], 201),
        'openmrs.example.com/ws/rest/v1/encounter*' => Http::response([
            'results' => [
                [
                    'uuid' => 'enc-uuid-e2e-1',
                    'encounterType' => ['display' => 'Consultation'],
                    'encounterDatetime' => '2026-11-20T10:00:00.000+0700',
                    'location' => ['display' => 'Poliklinik Umum'],
                    'obs' => [],
                    'orders' => [],
                ],
            ],
        ], 200),
    ]);

    app()->call([new ProvisionOpenMrsPatientJob($user->user_id), 'handle']);

    $link->refresh();
    expect($link->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link->patient_uuid)->toBe($provisionedUuid);

    // 4. User mengambil rekam medis lewat GET /api/medical-records (meskipun user tidak mengisi NIK, menggunakan linked patient_uuid miliknya sendiri)
    // Sekaligus mencoba menyuntikkan patient_uuid milik user lain lewat query parameter
    $otherUser = provisionTestUser(['openmrs_consent_at' => now()]);
    OpenmrsPatientLink::query()->create([
        'user_id' => $otherUser->user_id,
        'patient_uuid' => $otherUserUuid,
        'patient_identifier' => 'MR009999Y',
        'status' => OpenmrsPatientLink::StatusLinked,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
    ]);

    $recordsResponse = $this->getJson('/api/medical-records?patient='.$otherUserUuid.'&patient_uuid='.$otherUserUuid);
    $recordsResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.meta.patient_found', true)
        ->assertJsonPath('data.data.0.encounter_uuid', 'enc-uuid-e2e-1');

    Http::assertSent(fn (Request $req) => str_contains($req->url(), '/encounter') && str_contains($req->url(), 'patient='.$provisionedUuid));
    Http::assertNotSent(fn (Request $req) => str_contains($req->url(), $otherUserUuid));
});

// =========================================================================
// 6. ADMINISTRATIVE RECOVERY & CONFIGURATION STATUS COMMAND
// =========================================================================

test('openmrs:provisioning-status reports status counts without PHI and requires confirmation before GET-reconciled recovery', function () {
    Queue::fake();
    provisionOpenMrsConfig();

    $user1 = provisionTestUser([
        'name' => 'Rahmat Hidayat',
        'gender' => 'MALE',
        'date_of_birth' => '1990-01-01',
        'openmrs_consent_at' => now(),
    ]);
    $link1 = OpenmrsPatientLink::query()->create([
        'user_id' => $user1->user_id,
        'patient_identifier' => 'MR000501Y',
        'status' => OpenmrsPatientLink::StatusNeedsReconciliation,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
        'attempt_count' => 1,
        'last_attempt_at' => now()->subMinutes(20),
        'last_error_code' => 'connection_failed',
    ]);

    $user2 = provisionTestUser([
        'name' => 'Surya Saputra',
        'gender' => 'MALE',
        'date_of_birth' => '1991-02-02',
        'openmrs_consent_at' => now(),
    ]);
    $link2 = OpenmrsPatientLink::query()->create([
        'user_id' => $user2->user_id,
        'patient_identifier' => 'MR000502W',
        'status' => OpenmrsPatientLink::StatusProvisioning,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
        'attempt_count' => 1,
        'last_attempt_at' => now()->subMinutes(30),
    ]);

    $reconciledUuid1 = '77000000-0000-4000-8000-000000000501';
    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => function (Request $request) use ($reconciledUuid1) {
            if (str_contains($request->url(), 'identifier=MR000501Y')) {
                return Http::response([
                    'results' => [
                        [
                            'uuid' => $reconciledUuid1,
                            'identifiers' => [
                                ['identifier' => 'MR000501Y', 'voided' => false],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['results' => []], 200);
        },
    ]);

    // 1. Mode default (tanpa --recover): tidak memanggil OpenMRS dan tidak mengubah status
    $this->artisan('openmrs:provisioning-status')
        ->expectsOutputToContain('needs_reconciliation: 1')
        ->expectsOutputToContain('stale_provisioning')
        ->doesntExpectOutputToContain('Rahmat Hidayat')
        ->doesntExpectOutputToContain('MR000501Y')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect($link1->fresh()->status)->toBe(OpenmrsPatientLink::StatusNeedsReconciliation)
        ->and($link2->fresh()->status)->toBe(OpenmrsPatientLink::StatusProvisioning);

    // 2. Mode --recover tetapi operator menolak konfirmasi: tidak ada perubahan status
    $this->artisan('openmrs:provisioning-status --recover')
        ->expectsConfirmation('Lanjutkan rekonsiliasi GET ke OpenMRS untuk 2 record?', 'no')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect($link1->fresh()->status)->toBe(OpenmrsPatientLink::StatusNeedsReconciliation)
        ->and($link2->fresh()->status)->toBe(OpenmrsPatientLink::StatusProvisioning);

    // 3. Mode --recover dengan konfirmasi 'yes':
    // - link1 ditemukan di OpenMRS lewat GET -> menjadi linked tanpa POST
    // - link2 tidak ditemukan di OpenMRS lewat GET -> dikembalikan ke pending dan Job di-dispatch
    $this->artisan('openmrs:provisioning-status --recover')
        ->expectsConfirmation('Lanjutkan rekonsiliasi GET ke OpenMRS untuk 2 record?', 'yes')
        ->expectsOutputToContain('reconciled_linked: 1')
        ->expectsOutputToContain('requeued_pending: 1')
        ->assertSuccessful();

    expect($link1->fresh()->status)->toBe(OpenmrsPatientLink::StatusLinked)
        ->and($link1->fresh()->patient_uuid)->toBe($reconciledUuid1)
        ->and($link2->fresh()->status)->toBe(OpenmrsPatientLink::StatusPending);

    // Pastikan command recovery hanya mengirim GET, tidak pernah mengirim POST langsung
    Http::assertNotSent(fn (Request $req) => $req->method() === 'POST');
    Queue::assertPushed(ProvisionOpenMrsPatientJob::class, fn (ProvisionOpenMrsPatientJob $job) => $job->userId === $user2->user_id);
});

test('openmrs:provisioning-status reports NOT READY when identifier_location_uuid is empty, rejects --recover with re-queue, allows --recover --no-requeue via GET, and reports READY when configured', function () {
    Queue::fake();
    provisionOpenMrsConfig();
    config(['services.openmrs.patient_provisioning.identifier_location_uuid' => '']);

    $user = provisionTestUser([
        'name' => 'ZZ Rekonsiliasi Lokasi Kosong',
        'gender' => 'MALE',
        'date_of_birth' => '1990-01-15',
        'openmrs_consent_at' => now(),
    ]);

    $link = OpenmrsPatientLink::query()->create([
        'user_id' => $user->user_id,
        'patient_identifier' => 'MR000701R',
        'status' => OpenmrsPatientLink::StatusNeedsReconciliation,
        'link_source' => OpenmrsPatientLink::SourceSelfCreated,
        'attempt_count' => 1,
        'last_attempt_at' => now()->subMinutes(15),
        'last_error_code' => 'http_500',
    ]);

    Http::fake([
        'openmrs.example.com/ws/rest/v1/patient?*' => Http::response(['results' => []], 200),
    ]);

    // 1. Saat location kosong, status menampilkan MISSING (required) dan NOT READY
    $this->artisan('openmrs:provisioning-status')
        ->expectsOutputToContain('identifier_location_uuid: MISSING (required)')
        ->expectsOutputToContain('readiness: NOT READY')
        ->expectsOutputToContain('OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is required')
        ->assertSuccessful();

    Http::assertNothingSent();

    // 2. --recover (dengan re-queue default) ditolak saat location kosong
    $this->artisan('openmrs:provisioning-status --recover')
        ->expectsOutputToContain('Recovery dengan re-queue dibatalkan: Prasyarat konfigurasi provisioning belum lengkap (OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID is required).')
        ->assertFailed();

    Http::assertNothingSent();
    expect($link->fresh()->status)->toBe(OpenmrsPatientLink::StatusNeedsReconciliation);

    // 3. --recover --no-requeue tetap diizinkan berjalan (hanya GET) saat location kosong
    $this->artisan('openmrs:provisioning-status --recover --no-requeue')
        ->expectsConfirmation('Lanjutkan rekonsiliasi GET ke OpenMRS untuk 1 record?', 'yes')
        ->expectsOutputToContain('marked_failed: 1')
        ->assertSuccessful();

    expect($link->fresh()->status)->toBe(OpenmrsPatientLink::StatusFailed)
        ->and($link->fresh()->last_error_code)->toBe('reconciled_not_found');

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $req) => $req->method() === 'POST');
    Queue::assertNothingPushed();

    // 4. Saat identifier_location_uuid diisi UUID valid, readiness menjadi READY
    config(['services.openmrs.patient_provisioning.identifier_location_uuid' => 'aff27d58-a15c-49a6-9beb-d30dcfc0c66e']);

    $this->artisan('openmrs:provisioning-status')
        ->expectsOutputToContain('identifier_location_uuid: configured (valid UUID)')
        ->expectsOutputToContain('readiness: READY')
        ->assertSuccessful();
});
