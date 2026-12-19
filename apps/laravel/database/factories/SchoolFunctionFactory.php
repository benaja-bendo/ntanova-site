<?php

namespace Database\Factories;

use App\Models\Institution;
use App\Models\SchoolFunction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolFunction> */
class SchoolFunctionFactory extends Factory
{
    public function definition(): array
    {
        return ['institution_id' => Institution::factory(), 'template' => 'page', 'name' => 'Équipe de page', 'permissions' => ['page.consulter', 'page.proposer']];
    }
}
