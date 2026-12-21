<?php

namespace Database\Factories;

use App\Models\CampusCycle;
use App\Models\CampusFee;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CampusFee> */
class CampusFeeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'cycle' => 'autre_formation',
            'campus_id' => fn (array $attrs) => CampusCycle::factory()->create(['cycle' => $attrs['cycle']])->campus_id,
            'minimum' => 20000, 'maximum' => 20000, 'period' => 'mois', 'school_year' => '2026-2027',
            'declared_on' => '2026-09-10', 'confirmed_on' => '2026-09-11',
        ];
    }
}
