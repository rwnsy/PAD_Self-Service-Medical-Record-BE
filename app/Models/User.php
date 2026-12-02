<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['role_id', 'name', 'email', 'password', 'phone', 'nik', 'nik_hash', 'gender', 'date_of_birth', 'google_sub', 'email_verification_pending', 'is_active'])]
#[Hidden(['password', 'remember_token', 'phone', 'nik', 'nik_hash', 'google_sub', 'avatar_path', 'openmrs_consent_at'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $primaryKey = 'user_id';

    /** @var list<string> */
    protected $appends = ['avatar_url'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'nik' => 'encrypted',
            'email_verification_pending' => 'boolean',
            'date_of_birth' => 'date:Y-m-d',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'openmrs_consent_at' => 'datetime',
        ];
    }

    public static function hashNik(string $nik): string
    {
        return hash_hmac('sha256', $nik, (string) config('app.key'));
    }

    protected function phone(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value): ?string {
                if (! is_string($value) || $value === '') {
                    return null;
                }

                try {
                    return $this->fromEncryptedString($value);
                } catch (DecryptException $exception) {
                    Log::warning('Failed to decrypt user phone attribute.', [
                        'user_id' => $this->user_id,
                        'exception' => $exception::class,
                    ]);

                    return null;
                }
            },
            set: function (mixed $value): ?string {
                if (! is_string($value) || $value === '') {
                    return null;
                }

                return static::currentEncrypter()->encrypt($value, false);
            },
        );
    }

    /**
     * URL foto profil pengguna.
     * Mengembalikan URL publik file yang tersimpan jika ada,
     * atau avatar default lokal (SVG) tanpa mengirim data ke pihak ketiga.
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->avatar_path && Storage::disk('public')->exists($this->avatar_path)) {
                return Storage::disk('public')->url($this->avatar_path);
            }

            $name = $this->name ? trim($this->name) : 'User';

            return route('avatar.default', ['name' => $name]);
        });
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id', 'role_id');
    }

    public function healthRecords(): HasMany
    {
        return $this->hasMany(HealthRecord::class, 'user_id', 'user_id');
    }

    public function personalMedicalRecords(): HasMany
    {
        return $this->hasMany(PersonalMedicalRecord::class, 'user_id', 'user_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class, 'user_id', 'user_id');
    }

    public function integrationLogs(): HasMany
    {
        return $this->hasMany(IntegrationLog::class, 'user_id', 'user_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class, 'user_id', 'user_id');
    }

    public function updatedOpenmrsConfigs(): HasMany
    {
        return $this->hasMany(OpenmrsConfig::class, 'updated_by', 'user_id');
    }

    public function verificationCodes(): HasMany
    {
        return $this->hasMany(VerificationCode::class, 'user_id', 'user_id');
    }

    public function openmrsPatientLink(): HasOne
    {
        return $this->hasOne(OpenmrsPatientLink::class, 'user_id', 'user_id');
    }

    public function clinicalRecordSyncs(): HasMany
    {
        return $this->hasMany(ClinicalRecordSync::class, 'user_id', 'user_id');
    }

    public function calorieEstimations(): HasMany
    {
        return $this->hasMany(CalorieEstimation::class, 'user_id', 'user_id');
    }
}
