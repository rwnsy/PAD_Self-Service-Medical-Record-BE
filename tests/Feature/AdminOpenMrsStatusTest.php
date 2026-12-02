<?php

use App\Models\ActivityLog;
use App\Models\OpenmrsConfig;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function openMrsAdmin(array $attributes = []): User
{
    $role = Role::query()->firstOrCreate(['role_name' => 'ADMIN']);

    return User::factory()->for($role, 'role')->create($attributes);
}

test('admin can deactivate and reactivate openmrs config without resending password, keeping credential intact and logging to SYSTEM', function () {
    OpenmrsConfig::query()->delete();

    $admin = openMrsAdmin();
    $config = OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://openmrs-status.example.com/openmrs',
        'credential' => json_encode(['username' => 'admin', 'password' => 'KeepMeSecret!']),
        'is_active' => true,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $deactivateResponse = $this->patchJson('/api/admin/openmrs/config/status', [
        'is_active' => false,
    ]);

    $deactivateResponse
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'OpenMRS configuration deactivated successfully.')
        ->assertJsonPath('data.config_id', $config->config_id)
        ->assertJsonPath('data.is_active', false)
        ->assertJsonMissingPath('data.credential');

    expect($deactivateResponse->getContent())->not->toContain('KeepMeSecret!');
    expect($config->fresh()->is_active)->toBeFalse();
    expect(json_decode((string) $config->fresh()->credential, true))->toBe([
        'username' => 'admin',
        'password' => 'KeepMeSecret!',
    ]);

    $activateResponse = $this->patchJson('/api/admin/openmrs/config/status', [
        'is_active' => true,
    ]);

    $activateResponse
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'OpenMRS configuration activated successfully.')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonMissingPath('data.credential');

    expect($config->fresh()->is_active)->toBeTrue();

    $log = ActivityLog::query()
        ->where('user_id', $admin->user_id)
        ->where('action', 'OPENMRS_CONFIG_STATUS_CHANGE')
        ->latest('activity_id')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->description)->not->toContain('KeepMeSecret!');

    $this->getJson('/api/admin/logs?category=SYSTEM&user_id='.$admin->user_id)
        ->assertOk()
        ->assertJsonFragment(['action' => 'OPENMRS_CONFIG_STATUS_CHANGE']);

    Http::assertNothingSent();
});

test('activating openmrs config deactivates any other active openmrs_configs rows in the same transaction', function () {
    OpenmrsConfig::query()->delete();

    $admin = openMrsAdmin();

    $olderActive = OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://older-openmrs.example.com/openmrs',
        'credential' => json_encode(['username' => 'old', 'password' => 'oldpass']),
        'is_active' => true,
        'updated_by' => $admin->user_id,
    ]);
    $olderActive->forceFill(['created_at' => now()->subMinutes(5)])->save();

    $latestInactive = OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://latest-openmrs.example.com/openmrs',
        'credential' => json_encode(['username' => 'new', 'password' => 'newpass']),
        'is_active' => false,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertOk()
        ->assertJsonPath('data.config_id', $latestInactive->config_id)
        ->assertJsonPath('data.is_active', true);

    expect($latestInactive->fresh()->is_active)->toBeTrue();
    expect($olderActive->fresh()->is_active)->toBeFalse();
    expect(OpenmrsConfig::query()->where('is_active', true)->count())->toBe(1);

    Http::assertNothingSent();
});

test('activating openmrs config enforces SSRF validation and refuses disallowed URLs', function () {
    OpenmrsConfig::query()->delete();
    config(['services.openmrs.strict_ssrf' => true]);

    $admin = openMrsAdmin();
    $config = OpenmrsConfig::query()->create([
        'endpoint_url' => 'https://169.254.169.254/latest/meta-data',
        'credential' => json_encode(['username' => 'admin', 'password' => 'secret']),
        'is_active' => false,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect($config->fresh()->is_active)->toBeFalse();
    Http::assertNothingSent();
});

test('activating openmrs config rejects incomplete or empty credentials', function (string $badCredential) {
    OpenmrsConfig::query()->delete();

    $admin = openMrsAdmin();
    $config = OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://openmrs-cred.example.com/openmrs',
        'credential' => $badCredential,
        'is_active' => false,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect($config->fresh()->is_active)->toBeFalse();
    Http::assertNothingSent();
})->with([
    'missing password' => [json_encode(['username' => 'admin'])],
    'empty password' => [json_encode(['username' => 'admin', 'password' => ''])],
    'whitespace username' => [json_encode(['username' => '   ', 'password' => 'secret'])],
    'malformed json' => ['not-json'],
]);

test('openmrs config status toggle handles missing config, invalid payload, and authorization guards', function () {
    OpenmrsConfig::query()->delete();

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertUnauthorized();

    $userRole = Role::query()->firstOrCreate(['role_name' => 'USER']);
    $regularUser = User::factory()->for($userRole, 'role')->create();
    Sanctum::actingAs($regularUser);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertForbidden();

    $inactiveAdmin = openMrsAdmin(['is_active' => false]);
    Sanctum::actingAs($inactiveAdmin);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertForbidden();

    Sanctum::actingAs(openMrsAdmin());

    $this->patchJson('/api/admin/openmrs/config/status', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active']);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => 'not-a-bool'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active']);

    $this->patchJson('/api/admin/openmrs/config/status', ['is_active' => true])
        ->assertNotFound()
        ->assertJsonPath('success', false);

    Http::assertNothingSent();
});

test('openmrs test-connection returns 422 without sending HTTP when no configuration exists', function () {
    OpenmrsConfig::query()->delete();
    Sanctum::actingAs(openMrsAdmin());

    $this->postJson('/api/admin/openmrs/test-connection')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'No active OpenMRS configuration found.');

    Http::assertNothingSent();
});

test('openmrs test-connection returns 422 without sending HTTP when configuration is inactive', function () {
    OpenmrsConfig::query()->delete();

    $admin = openMrsAdmin();
    OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://openmrs-inactive.example.com/openmrs',
        'credential' => json_encode(['username' => 'admin', 'password' => 'secret']),
        'is_active' => false,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $this->postJson('/api/admin/openmrs/test-connection')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'No active OpenMRS configuration found.');

    Http::assertNothingSent();
});

test('openmrs test-connection returns 422 without sending HTTP when credentials are incomplete or empty', function (string $badCredential) {
    OpenmrsConfig::query()->delete();

    $admin = openMrsAdmin();
    OpenmrsConfig::query()->create([
        'endpoint_url' => 'http://openmrs-bad-cred.example.com/openmrs',
        'credential' => $badCredential,
        'is_active' => true,
        'updated_by' => $admin->user_id,
    ]);

    Sanctum::actingAs($admin);

    $this->postJson('/api/admin/openmrs/test-connection')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'OpenMRS credential format is invalid.');

    Http::assertNothingSent();
})->with([
    'missing password' => [json_encode(['username' => 'admin'])],
    'empty password' => [json_encode(['username' => 'admin', 'password' => ''])],
    'whitespace username' => [json_encode(['username' => '   ', 'password' => 'secret'])],
    'malformed json' => ['not-json'],
]);
