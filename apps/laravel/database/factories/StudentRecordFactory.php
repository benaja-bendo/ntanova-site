<?php

namespace Database\Factories;

use App\Models\Institution;
use App\Models\StudentRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StudentRecord> */
class StudentRecordFactory extends Factory
{
    public function definition(): array
    {
        return [
            'institution_id' => Institution::factory(), 'reference' => 'ETU-'.fake()->unique()->numerify('######'), 'alias' => 'Élève fictif '.fake()->bothify('??##'),
        ];
    }
}
