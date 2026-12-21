<?php

namespace Database\Factories;

use App\Models\CampusCycle;
use App\Models\CampusProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CampusProgram> */
class CampusProgramFactory extends Factory
{
    public function definition(): array
    {
        return [
            'cycle' => 'autre_formation',
            'campus_id' => fn (array $attrs) => CampusCycle::factory()->create(['cycle' => $attrs['cycle']])->campus_id,
            'title' => 'Cours d’anglais fictif',
            'schedules' => ['soir'],
        ];
    }
}
