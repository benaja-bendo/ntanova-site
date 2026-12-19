<?php

namespace Database\Factories;

use App\Models\AcademicGroup;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\StudentRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Enrollment> */
class EnrollmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_group_id' => AcademicGroup::factory(),
            'campus_id' => fn ($attrs) => AcademicGroup::findOrFail($attrs['academic_group_id'])->campus_id,
            'school_year' => fn ($attrs) => AcademicGroup::findOrFail($attrs['academic_group_id'])->school_year,
            'institution_id' => fn ($attrs) => Campus::findOrFail($attrs['campus_id'])->institution_id,
            'student_record_id' => fn ($attrs) => StudentRecord::factory()->state(['institution_id' => $attrs['institution_id']]),
            'prepared_by' => User::factory(), 'starts_at' => now()->subMonth(), 'ends_at' => now()->addMonths(6),
        ];
    }
}
