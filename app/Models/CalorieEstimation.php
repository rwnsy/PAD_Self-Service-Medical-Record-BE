<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

#[Fillable([
    'user_id',
    'food_name',
    'estimated_calories',
    'total_calories_min',
    'total_calories_max',
    'image_path',
    'foods',
    'notes',
    'source',
    'is_mock',
    'recorded_at',
])]
#[Hidden(['image_path'])]
class CalorieEstimation extends Model
{
    protected $primaryKey = 'calorie_estimation_id';

    /** @var list<string> */
    protected $appends = ['image_url', 'total_calories_formatted', 'simulation_label'];

    protected function casts(): array
    {
        return [
            'estimated_calories' => 'integer',
            'total_calories_min' => 'integer',
            'total_calories_max' => 'integer',
            'foods' => 'array',
            'is_mock' => 'boolean',
            'recorded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    protected function imageUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            if (! is_string($this->image_path) || $this->image_path === '') {
                return null;
            }

            $filename = basename($this->image_path);

            return URL::temporarySignedRoute(
                'calorie-estimation.image',
                now()->addHours(24),
                ['filename' => $filename],
            );
        });
    }

    protected function totalCaloriesFormatted(): Attribute
    {
        return Attribute::get(function (): string {
            return "~{$this->total_calories_min}–{$this->total_calories_max} kkal";
        });
    }

    protected function simulationLabel(): Attribute
    {
        return Attribute::get(function (): string {
            return $this->is_mock ? 'Data Simulasi (Mock)' : 'Estimasi Kalori';
        });
    }
}
