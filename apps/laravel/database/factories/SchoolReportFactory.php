<?php

namespace Database\Factories;

use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SchoolReport> */
class SchoolReportFactory extends Factory
{
    public function definition(): array
    {
        return ['request_id' => fn () => Str::uuid()->toString(), 'author_id' => User::factory(), 'school_name' => 'École des Plateaux', 'kind' => 'privee',
            'city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'origin' => 'direction', 'evidence' => [], 'dialogue' => []];
    }
}
