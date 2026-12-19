<?php

namespace Database\Factories;

use App\Models\AcademicGroup;
use App\Models\AcademicResult;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AcademicResult> */
class AcademicResultFactory extends Factory
{
    public function definition(): array
    {
        return [
            'author_assignment_id' => TeachingAssignment::factory()->state(['permissions' => ['saisir', 'publier', 'corriger']]),
            'academic_group_id' => fn ($attrs) => TeachingAssignment::findOrFail($attrs['author_assignment_id'])->academic_group_id,
            'subject' => fn ($attrs) => TeachingAssignment::findOrFail($attrs['author_assignment_id'])->subject,
            'enrollment_id' => fn ($attrs) => Enrollment::factory()->for(AcademicGroup::findOrFail($attrs['academic_group_id']), 'groupe'),
            'score' => '12',
        ];
    }

    public function publie(): static
    {
        return $this->state(['publisher_assignment_id' => fn (array $attrs) => $attrs['author_assignment_id'], 'published_at' => now(), 'revision' => 2]);
    }
}
