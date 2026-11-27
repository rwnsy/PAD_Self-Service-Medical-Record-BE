<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'health_record_id',
    'patient_uuid',
    'record_type',
    'payload',
    'idempotency_key',
    'encounter_uuid',
    'observation_uuids',
    'sync_status',
    'attempt_count',
    'last_attempt_at',
    'last_error_code',
    'synced_at',
])]
class ClinicalRecordSync extends Model
{
    public const StatusPending = 'pending';

    public const StatusProcessing = 'processing';

    public const StatusSynced = 'synced';

    public const StatusFailed = 'failed';

    public const StatusNeedsReconciliation = 'needs_reconciliation';

    public const StatusVoided = 'voided';

    public const TypeBmi = 'bmi';

    public const TypeBloodPressure = 'blood_pressure';

    public const TypeCombinedVitals = 'combined_vitals';

    public const TypeDemographicUpdate = 'demographic_update';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'observation_uuids' => 'array',
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function healthRecord(): BelongsTo
    {
        return $this->belongsTo(HealthRecord::class, 'health_record_id', 'health_record_id');
    }
}
