<?php

use App\Models\ActivityLog;
use App\Models\OpenmrsPatientLink;
use App\Models\Role;
use App\Models\User;
use App\Services\PatientProvisioningService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function createAdminActor(array $attributes = []): User
{
    $role = Role::query()->firstOrCreate(['role_name' => 'ADMIN']);

    return User::factory()->for($role, 'role')->create($attributes);
}

test('admin can create a verified USER account with awaiting_profile OpenMRS link, safe response, system log, and zero external requests', function () {
    Mail::fake();
    $admin = createAdminActor();
    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/admin/users', [
        'name' => 'Pasien Baru',
        'email' => 'Pasien.Baru@Example.com',
        'password' => 'SecretPass123',
        'password_confirmation' => 'SecretPass123',
        'phone' => '081234567890',
        'nik' => '3201010101010099',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'User created successfully.')
        ->assertJsonPath('data.name', 'Pasien Baru')
        ->assertJsonPath('data.email', 'pasien.baru@example.com')
        ->assertJsonPath('data.role', 'USER')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.email_verification_pending', false)
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.nik')
        ->assertJsonMissingPath('data.phone');

    expect($response->json('data.email_verified_at'))->not->toBeNull();

    $createdUserId = (int) $response->json('data.user_id');
    $createdUser = User::query()->findOrFail($createdUserId);

    expect(Hash::check('SecretPass123', (string) $createdUser->password))->toBeTrue();
    expect($createdUser->nik_hash)->toBe(User::hashNik('3201010101010099'));
    expect($createdUser->email_verified_at)->not->toBeNull();
    expect($createdUser->email_verification_pending)->toBeFalse();

    $this->assertDatabaseHas('openmrs_patient_links', [
        'user_id' => $createdUserId,
        'status' => OpenmrsPatientLink::StatusAwaitingProfile,
    ]);

    Mail::assertNothingSent();
    Http::assertNothingSent();

    $log = ActivityLog::query()
        ->where('user_id', $admin->user_id)
        ->where('action', 'ADMIN_USER_CREATE')
        ->latest('created_at')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->description)
        ->not->toContain('SecretPass123')
        ->not->toContain('3201010101010099')
        ->not->toContain('081234567890');

    $this->getJson('/api/admin/logs?category=SYSTEM&user_id='.$admin->user_id)
        ->assertOk()
        ->assertJsonFragment(['action' => 'ADMIN_USER_CREATE']);

    // Newly created user can log in immediately without email verification
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/login', [
        'email' => 'pasien.baru@example.com',
        'password' => 'SecretPass123',
    ])->assertOk()->assertJsonPath('success', true);

    Http::assertNothingSent();
});

test('admin can create an ADMIN account without creating openmrs_patient_links or calling OpenMRS', function () {
    Mail::fake();
    $admin = createAdminActor();
    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/admin/users', [
        'name' => 'Admin Baru',
        'email' => 'admin.baru@example.com',
        'password' => 'AdminSecret123',
        'password_confirmation' => 'AdminSecret123',
        'role' => 'admin',
        'gender' => 'male',
        'date_of_birth' => '1990-05-10',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.role', 'ADMIN')
        ->assertJsonPath('data.gender', 'MALE')
        ->assertJsonPath('data.email_verification_pending', false)
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.nik')
        ->assertJsonMissingPath('data.phone');

    $createdAdminId = (int) $response->json('data.user_id');
    $createdAdmin = User::query()->findOrFail($createdAdminId);

    expect($createdAdmin->date_of_birth?->format('Y-m-d'))->toBe('1990-05-10');

    $this->assertDatabaseMissing('openmrs_patient_links', [
        'user_id' => $createdAdminId,
    ]);

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('admin user creation validates required fields, uniqueness, password, role, and demographics', function () {
    $admin = createAdminActor();
    $existingRole = Role::query()->firstOrCreate(['role_name' => 'USER']);
    User::factory()->for($existingRole, 'role')->create([
        'email' => 'existing-admin-create@example.com',
        'nik' => '3201010101010088',
        'nik_hash' => User::hashNik('3201010101010088'),
    ]);
    Sanctum::actingAs($admin);

    $this->postJson('/api/admin/users', [])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name', 'email', 'password', 'password_confirmation']);

    $this->postJson('/api/admin/users', [
        'name' => 'Missing Confirmation',
        'email' => 'missing-confirmation@example.com',
        'password' => 'ValidPass123',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password', 'password_confirmation']);

    $this->postJson('/api/admin/users', [
        'name' => 'Mismatched Confirmation',
        'email' => 'mismatched-confirmation@example.com',
        'password' => 'ValidPass123',
        'password_confirmation' => 'DifferentPass123',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    $this->postJson('/api/admin/users', [
        'name' => 'Duplicate & Invalid',
        'email' => 'EXISTING-ADMIN-CREATE@example.com',
        'password' => 'short',
        'password_confirmation' => 'mismatch',
        'role' => 'SUPERADMIN',
        'nik' => '3201010101010088',
        'gender' => 'OTHER',
        'date_of_birth' => '2999-01-01',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password', 'role', 'nik', 'gender', 'date_of_birth']);

    Http::assertNothingSent();
});

test('admin user creation logs a warning without PII when OpenMRS link initialization fails', function () {
    $admin = createAdminActor();
    Sanctum::actingAs($admin);

    $provisioningMock = Mockery::mock(PatientProvisioningService::class);
    $provisioningMock->shouldReceive('initializeForRegisteredUser')
        ->once()
        ->andThrow(new RuntimeException('Simulated DB lock timeout'));
    $this->app->instance(PatientProvisioningService::class, $provisioningMock);

    Log::shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message, array $context): bool {
            $serialized = json_encode($context) ?: '';

            return $message === 'Failed to initialize OpenMRS patient link for admin-created user.'
                && isset($context['user_id'])
                && ($context['exception'] ?? null) === RuntimeException::class
                && ! str_contains($serialized, 'init-fail@example.com')
                && ! str_contains($serialized, 'SecretPass123');
        });

    $this->postJson('/api/admin/users', [
        'name' => 'Init Fail User',
        'email' => 'init-fail@example.com',
        'password' => 'SecretPass123',
        'password_confirmation' => 'SecretPass123',
    ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.email', 'init-fail@example.com');

    Http::assertNothingSent();
});

test('admin user creation enforces authentication, admin role, and active account status', function () {
    $payload = [
        'name' => 'Unauthorized Target',
        'email' => 'unauthorized-target@example.com',
        'password' => 'SecretPass123',
        'password_confirmation' => 'SecretPass123',
    ];

    $this->postJson('/api/admin/users', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('success', false);

    $userRole = Role::query()->firstOrCreate(['role_name' => 'USER']);
    $regularUser = User::factory()->for($userRole, 'role')->create();
    Sanctum::actingAs($regularUser);

    $this->postJson('/api/admin/users', $payload)
        ->assertForbidden()
        ->assertJsonPath('success', false);

    $inactiveAdmin = createAdminActor(['is_active' => false]);
    Sanctum::actingAs($inactiveAdmin);

    $this->postJson('/api/admin/users', $payload)
        ->assertForbidden()
        ->assertJsonPath('success', false);

    $this->assertDatabaseMissing('users', ['email' => 'unauthorized-target@example.com']);
    Http::assertNothingSent();
});
