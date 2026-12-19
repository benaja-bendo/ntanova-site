<?php

namespace Database\Factories;

use App\Models\AcademicGroup;
use App\Models\AttendanceRecord;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AttendanceRecord> */
class AttendanceRecordFactory extends Factory
{
    public function definition(): array
    {
        return [
            'teaching_assignment_id' => TeachingAssignment::factory(),
            'academic_group_id' => fn ($attrs) => TeachingAssignment::findOrFail($attrs['teaching_assignment_id'])->academic_group_id,
            'enrollment_id' => fn ($attrs) => Enrollment::factory()->for(AcademicGroup::findOrFail($attrs['academic_group_id']), 'groupe'),
            'subject' => fn ($attrs) => TeachingAssignment::findOrFail($attrs['teaching_assignment_id'])->subject,
            'lesson_on' => now('Africa/Brazzaville')->toDateString(), 'present' => true,
        ];
    }
}
