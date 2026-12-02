<?php

use App\Mail\VerificationCodeMail;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(DatabaseTransactions::class);

function profileUser(array $attributes = []): User
{
    $role = Role::query()->firstOrCreate(['role_name' => 'USER']);

    return User::factory()->for($role, 'role')->create($attributes);
}

test('an existing user without optional profile fields can retrieve their own profile', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user_id', $user->user_id)
        ->assertJsonPath('data.gender', null)
        ->assertJsonPath('data.date_of_birth', null)
        ->assertJsonMissingPath('data.nik');
});

test('an authenticated user can complete profile data without changing their role', function () {
    $user = profileUser();
    $adminRole = Role::query()->firstOrCreate(['role_name' => 'ADMIN']);
    Sanctum::actingAs($user);

    $response = $this->patchJson('/api/profile', [
        'name' => 'Siti Aminah',
        'nik' => '3201010101010001',
        'gender' => 'female',
        'date_of_birth' => '1999-01-01',
        'role_id' => $adminRole->role_id,
    ]);

    $response
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Siti Aminah')
        ->assertJsonPath('data.gender', 'FEMALE')
        ->assertJsonPath('data.date_of_birth', '1999-01-01')
        ->assertJsonMissingPath('data.nik');

    $this->assertDatabaseHas('users', [
        'user_id' => $user->user_id,
        'role_id' => $user->role_id,
        'gender' => 'FEMALE',
        'nik_hash' => User::hashNik('3201010101010001'),
    ]);
});

test('an email change requires verification and sends a verification code', function () {
    Mail::fake();
    $user = profileUser([
        'email' => 'old-profile@example.com',
        'email_verified_at' => now(),
        'email_verification_pending' => false,
    ]);
    Sanctum::actingAs($user);

    $this->putJson('/api/profile', ['email' => 'new-profile@example.com'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.email', 'new-profile@example.com')
        ->assertJsonPath('data.email_verification_pending', true);

    Mail::assertSent(VerificationCodeMail::class, 'new-profile@example.com');

    expect($user->refresh()->email_verified_at)->toBeNull();
    expect($user->email_verification_pending)->toBeTrue();
});

test('a NIK cannot be reused by another account', function () {
    $firstUser = profileUser([
        'nik' => '3201010101010001',
        'nik_hash' => User::hashNik('3201010101010001'),
    ]);
    $secondUser = profileUser();
    Sanctum::actingAs($secondUser);

    $this->patchJson('/api/profile', ['nik' => '3201010101010001'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['nik']);

    expect($firstUser->nik)->toBe('3201010101010001');
});

test('profile updates require authentication', function () {
    $this->patchJson('/api/profile', ['name' => 'Unauthenticated User'])
        ->assertUnauthorized()
        ->assertJsonPath('success', false);
});

test('an authenticated user can change password, keep current token, revoke other tokens, and log activity without secrets', function () {
    $user = profileUser(['password' => 'OldPassword123']);
    $currentToken = $user->createToken('current-device');
    $otherToken = $user->createToken('other-device');

    $this->withToken($currentToken->plainTextToken)
        ->putJson('/api/profile/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])
        ->assertOk()
        ->assertExactJson([
            'success' => true,
            'message' => 'Password updated successfully.',
            'data' => null,
        ]);

    $user->refresh();
    expect(Hash::check('NewPassword456', (string) $user->password))->toBeTrue();
    expect(Hash::check('OldPassword123', (string) $user->password))->toBeFalse();

    $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);

    $this->app['auth']->forgetGuards();
    $this->withToken($currentToken->plainTextToken)
        ->getJson('/api/me')
        ->assertOk();

    $this->app['auth']->forgetGuards();
    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/me')
        ->assertUnauthorized();

    $log = ActivityLog::query()
        ->where('user_id', $user->user_id)
        ->where('action', 'PASSWORD_CHANGE')
        ->latest('created_at')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->description)
        ->not->toContain('OldPassword123')
        ->not->toContain('NewPassword456');

    $adminRole = Role::query()->firstOrCreate(['role_name' => 'ADMIN']);
    $admin = User::factory()->for($adminRole, 'role')->create();
    Sanctum::actingAs($admin);

    $this->getJson('/api/admin/logs?category=DATA&user_id='.$user->user_id)
        ->assertOk()
        ->assertJsonFragment(['action' => 'PASSWORD_CHANGE']);
});

test('password change rejects wrong current password without leaking new password comparison', function () {
    $user = profileUser(['password' => 'OldPassword123']);
    Sanctum::actingAs($user);

    $this->putJson('/api/profile/password', [
        'current_password' => 'WrongPassword123',
        'password' => 'WrongPassword123',
        'password_confirmation' => 'WrongPassword123',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['current_password'])
        ->assertJsonMissingValidationErrors(['password']);

    expect(Hash::check('OldPassword123', (string) $user->refresh()->password))->toBeTrue();
});

test('password change rejects new password identical to current password without leaking old password', function () {
    $user = profileUser(['password' => 'OldPassword123']);
    Sanctum::actingAs($user);

    $response = $this->putJson('/api/profile/password', [
        'current_password' => 'OldPassword123',
        'password' => 'OldPassword123',
        'password_confirmation' => 'OldPassword123',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['password']);

    expect(json_encode($response->json('errors')))->not->toContain('OldPassword123');
});

test('password change validates minimum length and confirmation', function () {
    $user = profileUser(['password' => 'OldPassword123']);
    Sanctum::actingAs($user);

    $this->putJson('/api/profile/password', [
        'current_password' => 'OldPassword123',
        'password' => 'short',
        'password_confirmation' => 'mismatch',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    $this->putJson('/api/profile/password', [
        'current_password' => 'OldPassword123',
        'password' => 'ValidPass123',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password', 'password_confirmation']);
});

test('password change rejects Google-only accounts without a local password', function () {
    $user = profileUser([
        'password' => null,
        'google_sub' => 'google-sub-password-test',
    ]);
    Sanctum::actingAs($user);

    $this->putJson('/api/profile/password', [
        'current_password' => 'Anything123',
        'password' => 'NewPassword456',
        'password_confirmation' => 'NewPassword456',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['current_password']);

    expect($user->refresh()->password)->toBeNull();
});

test('password change requires authentication and an active account', function () {
    $this->putJson('/api/profile/password', [
        'current_password' => 'OldPassword123',
        'password' => 'NewPassword456',
        'password_confirmation' => 'NewPassword456',
    ])
        ->assertUnauthorized()
        ->assertJsonPath('success', false);

    $inactiveUser = profileUser([
        'password' => 'OldPassword123',
        'is_active' => false,
    ]);
    Sanctum::actingAs($inactiveUser);

    $this->putJson('/api/profile/password', [
        'current_password' => 'OldPassword123',
        'password' => 'NewPassword456',
        'password_confirmation' => 'NewPassword456',
    ])
        ->assertForbidden()
        ->assertJsonPath('success', false);
});

test('password change ignores user_id in request body and cannot modify another user', function () {
    $actor = profileUser(['password' => 'ActorPass123']);
    $victim = profileUser(['password' => 'VictimPass123']);
    Sanctum::actingAs($actor);

    $this->putJson('/api/profile/password', [
        'user_id' => $victim->user_id,
        'current_password' => 'ActorPass123',
        'password' => 'ActorNewPass456',
        'password_confirmation' => 'ActorNewPass456',
    ])->assertOk();

    expect(Hash::check('ActorNewPass456', (string) $actor->refresh()->password))->toBeTrue();
    expect(Hash::check('VictimPass123', (string) $victim->refresh()->password))->toBeTrue();
});

test('password change is rate limited after 5 attempts per minute', function () {
    $user = profileUser(['password' => 'OldPassword123']);
    Sanctum::actingAs($user);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->putJson('/api/profile/password', [
            'current_password' => 'WrongPassword123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertUnprocessable();
    }

    $this->putJson('/api/profile/password', [
        'current_password' => 'WrongPassword123',
        'password' => 'NewPassword456',
        'password_confirmation' => 'NewPassword456',
    ])->assertTooManyRequests();
});

test('an authenticated user can update and view their own Indonesian mobile phone encrypted at rest', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->patchJson('/api/profile', ['phone' => ' 0812-3456-7890 '])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.phone', '081234567890')
        ->assertJsonMissingPath('data.nik');

    $rawPhone = DB::table('users')->where('user_id', $user->user_id)->value('phone');
    expect($rawPhone)->not->toBeNull()->not->toBe('081234567890');

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.phone', '081234567890')
        ->assertJsonMissingPath('data.nik');

    $this->putJson('/api/profile', ['phone' => '+62 812.3456.7890'])
        ->assertOk()
        ->assertJsonPath('data.phone', '+6281234567890');

    $this->patchJson('/api/profile', ['phone' => '6281398765432'])
        ->assertOk()
        ->assertJsonPath('data.phone', '6281398765432');

    $log = ActivityLog::query()
        ->where('user_id', $user->user_id)
        ->where('action', 'PROFILE_UPDATE')
        ->latest('created_at')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->description)->not->toContain('6281398765432');

    $this->patchJson('/api/profile', ['phone' => ''])
        ->assertOk()
        ->assertJsonPath('data.phone', null);

    expect($user->fresh()->phone)->toBeNull();
});

test('profile phone update rejects non-Indonesian or malformed mobile numbers', function (string $invalidPhone) {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->patchJson('/api/profile', ['phone' => $invalidPhone])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['phone']);
})->with([
    'too short' => ['08123456'],
    'too long' => ['0812345678901234'],
    'non-Indonesian prefix' => ['+14155550100'],
    'landline prefix' => ['02155512345'],
    'invalid zero after 8' => ['08012345678'],
    'letters' => ['0812abcd5678'],
]);

test('corrupted encrypted phone returns null and logs warning without PII', function () {
    $user = profileUser();
    $corruptedValue = 'not-valid-encrypted-081299998888';

    DB::table('users')
        ->where('user_id', $user->user_id)
        ->update(['phone' => $corruptedValue]);

    Log::shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message, array $context) use ($user, $corruptedValue): bool {
            $serialized = json_encode($context) ?: '';

            return $message === 'Failed to decrypt user phone attribute.'
                && ($context['user_id'] ?? null) === $user->user_id
                && ($context['exception'] ?? null) === DecryptException::class
                && ! str_contains($serialized, $corruptedValue)
                && ! str_contains($serialized, '081299998888');
        });

    Sanctum::actingAs($user->fresh());

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.phone', null);
});

test('admin user endpoints keep phone and nik hidden even when populated', function () {
    $user = profileUser([
        'phone' => '081234567890',
        'nik' => '3201010101010077',
        'nik_hash' => User::hashNik('3201010101010077'),
    ]);
    $adminRole = Role::query()->firstOrCreate(['role_name' => 'ADMIN']);
    $admin = User::factory()->for($adminRole, 'role')->create();
    Sanctum::actingAs($admin);

    $listResponse = $this->getJson('/api/admin/users?search='.urlencode($user->email))
        ->assertOk();

    $listedUser = collect($listResponse->json('data.data'))
        ->firstWhere('user_id', $user->user_id);

    expect($listedUser)->not->toBeNull();
    expect($listedUser)->not->toHaveKey('phone')->not->toHaveKey('nik');

    $this->getJson("/api/admin/users/{$user->user_id}")
        ->assertOk()
        ->assertJsonMissingPath('data.phone')
        ->assertJsonMissingPath('data.nik');

    $this->patchJson("/api/admin/users/{$user->user_id}/status", ['is_active' => false])
        ->assertOk()
        ->assertJsonMissingPath('data.phone')
        ->assertJsonMissingPath('data.nik');
});
