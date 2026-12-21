<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\CampusCycle;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CampusCycle> */
class CampusCycleFactory extends Factory
{
    public function definition(): array
    {
        return ['campus_id' => Campus::factory()->publiee(), 'cycle' => 'autre_formation'];
    }
}
