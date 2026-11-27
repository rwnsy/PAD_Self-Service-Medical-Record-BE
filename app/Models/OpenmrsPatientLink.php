<?php

namespace App\Models;

use Database\Factories\OpenmrsPatientLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'patient_uuid',
    'person_uuid',
    'patient_identifier',
    'status',
    'link_source',
    'verified_at',
    'verified_by',
    'attempt_count',
    'last_attempt_at',
    'last_error_code',
])]
class OpenmrsPatientLink extends Model
{
    /** @use HasFactory<OpenmrsPatientLinkFactory> */
    use HasFactory;

    /** User belum melengkapi data demografis wajib. */
    public const StatusAwaitingProfile = 'awaiting_profile';

    /** Profil lengkap, tetapi persetujuan pemrosesan data ke OpenMRS belum tercatat. */
    public const StatusAwaitingConsent = 'awaiting_consent';

    /** Siap diproses; Job boleh mengirim POST. Satu-satunya status yang boleh berpindah ke provisioning. */
    public const StatusPending = 'pending';

    /** POST sedang/telah dikirim dan hasilnya belum diproses. */
    public const StatusProvisioning = 'provisioning';

    /** Patient terverifikasi; patient_uuid tersimpan. */
    public const StatusLinked = 'linked';

    /** Hasil request ke OpenMRS tidak pasti; POST ulang otomatis dilarang. */
    public const StatusNeedsReconciliation = 'needs_reconciliation';

    /** Gagal dengan hasil yang diketahui (Patient pasti tidak dibuat oleh request tersebut). */
    public const StatusFailed = 'failed';

    public const SourceSelfCreated = 'self_created';

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by', 'user_id');
    }
}
