<?php

namespace Database\Factories;

use App\Models\AcademicGroup;
use App\Models\Campus;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AcademicGroup> */
class AcademicGroupFactory extends Factory
{
    public function definition(): array
    {
        return [
            'campus_id' => Campus::factory(), 'school_year' => now()->year.'-'.now()->addYear()->year, 'program' => 'Licence de lettres', 'label' => 'Groupe A',
        ];
    }
}
