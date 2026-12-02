<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\UploadProfilePhotoRequest;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\ActivityLogService;
use App\Services\PatientProvisioningService;
use App\Services\VerificationCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class ProfileController extends Controller
{
    public function update(UpdateProfileRequest $request, VerificationCodeService $verificationCodes): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $emailChanged = isset($validated['email']) && $validated['email'] !== $user->email;

        $hasConsentInput = array_key_exists('openmrs_consent', $validated);
        $consentValue = $hasConsentInput ? $validated['openmrs_consent'] : null;
        unset($validated['openmrs_consent']);

        if (isset($validated['nik'])) {
            $validated['nik_hash'] = User::hashNik($validated['nik']);
        }

        if ($emailChanged) {
            $validated['email_verified_at'] = null;
            $validated['email_verification_pending'] = true;
        }

        DB::transaction(function () use ($user, $validated, $hasConsentInput, $consentValue): void {
            $attributes = $validated;

            if ($hasConsentInput) {
                if ($consentValue === true) {
                    if ($user->openmrs_consent_at === null) {
                        $attributes['openmrs_consent_at'] = now();
                    }
                } else {
                    $attributes['openmrs_consent_at'] = null;
                }
            }

            $user->forceFill($attributes)->save();
            app(PatientProvisioningService::class)->evaluateAndSchedule($user);
        });

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($user->user_id, 'PROFILE_UPDATE', 'User updated profile information.');

        if ($emailChanged) {
            try {
                $retryAfter = $verificationCodes->requestCode(
                    $user,
                    $user->email,
                    VerificationCode::EmailVerification,
                    $request->ip(),
                );
            } catch (Throwable) {
                return $this->failure('Profile updated, but the verification email could not be sent. Please resend the code.', 503);
            }

            if ($retryAfter > 0) {
                return $this->success('Profile updated. Please wait before requesting an email verification code.', [
                    'user' => $user->fresh()->makeVisible('phone'),
                    'retry_after' => $retryAfter,
                ]);
            }

            return $this->success('Profile updated. Verify the new email address to complete the change.', $user->fresh()->makeVisible('phone'));
        }

        return $this->success('Profile updated successfully.', $user->fresh()->makeVisible('phone'));
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $request): void {
            $user->forceFill([
                'password' => $request->validated('password'),
            ])->save();

            $currentToken = $user->currentAccessToken();
            $tokensQuery = $user->tokens();

            if ($currentToken instanceof PersonalAccessToken) {
                $tokensQuery->whereKeyNot($currentToken->getKey());
            }

            $tokensQuery->delete();
        });

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($user->user_id, 'PASSWORD_CHANGE', 'User changed account password.');

        return $this->success('Password updated successfully.');
    }

    public function openmrsStatus(Request $request, PatientProvisioningService $provisioningService): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success(
            'OpenMRS patient integration status retrieved successfully.',
            $provisioningService->getPatientStatusSummary($user),
        );
    }

    public function uploadPhoto(UploadProfilePhotoRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $file = $request->file('photo');

        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $filename = (string) Str::uuid().'.'.strtolower($extension);
        $path = $file->storeAs('avatars', $filename, 'public');

        if (! $path) {
            return $this->failure('Gagal menyimpan file foto profil.', 500);
        }

        $oldPath = $user->avatar_path;

        // Simpan perubahan ke database terlebih dahulu
        $user->forceFill(['avatar_path' => $path])->save();

        // Hapus foto lama hanya setelah penyimpanan foto baru berhasil
        if ($oldPath && $oldPath !== $path && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        $freshUser = $user->fresh();

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($user->user_id, 'PROFILE_PHOTO_UPLOAD', 'User uploaded a new profile photo.');

        return $this->success('Foto profil berhasil diperbarui.', [
            'avatar_url' => $freshUser->avatar_url,
            'user' => $freshUser,
        ]);
    }

    public function deletePhoto(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $oldPath = $user->avatar_path;

        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        $user->forceFill(['avatar_path' => null])->save();
        $freshUser = $user->fresh();

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($user->user_id, 'PROFILE_PHOTO_DELETE', 'User deleted their profile photo.');

        return $this->success('Foto profil berhasil dihapus.', [
            'avatar_url' => $freshUser->avatar_url,
            'user' => $freshUser,
        ]);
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
