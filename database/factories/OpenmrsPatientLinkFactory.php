<?php

namespace Database\Factories;

use App\Models\OpenmrsPatientLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OpenmrsPatientLink>
 */
class OpenmrsPatientLinkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => OpenmrsPatientLink::StatusAwaitingProfile,
            'link_source' => OpenmrsPatientLink::SourceSelfCreated,
            'attempt_count' => 0,
        ];
    }

    public function linked(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => OpenmrsPatientLink::StatusLinked,
            'patient_uuid' => (string) Str::uuid(),
            'patient_identifier' => 'TEST'.Str::upper(Str::random(8)),
        ]);
    }
}
