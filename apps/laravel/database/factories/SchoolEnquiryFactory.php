<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SchoolEnquiry> */
class SchoolEnquiryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'request_id' => Str::uuid(),
            'campus_id' => Campus::factory()->publiee()->state([
                'public_slug' => 'ecole-fictive', 'public_number' => fake()->unique()->numberBetween(100000, 999999),
            ]),
            'institution_id' => fn (array $valeurs) => Campus::findOrFail($valeurs['campus_id'])->institution_id,
            'destination' => fn (array $valeurs) => SchoolEnquiry::destination(Campus::findOrFail($valeurs['campus_id'])),
            'question' => 'Quels jours ont lieu les cours du soir ?',
            'consented_at' => now(),
        ];
    }

    public function pourSite(Campus $site): static
    {
        return $this->state([
            'campus_id' => $site->id,
            'institution_id' => $site->institution_id,
            'destination' => SchoolEnquiry::destination($site),
        ]);
    }
}
