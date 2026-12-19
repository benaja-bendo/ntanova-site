<?php

namespace Database\Factories;

use App\Models\AcademicResult;
use App\Models\ResultCorrection;
use App\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ResultCorrection> */
class ResultCorrectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_result_id' => AcademicResult::factory()->publie(),
            'academic_group_id' => fn ($attrs) => AcademicResult::findOrFail($attrs['academic_result_id'])->academic_group_id,
            'subject' => fn ($attrs) => AcademicResult::findOrFail($attrs['academic_result_id'])->subject,
            'author_assignment_id' => fn ($attrs) => AcademicResult::findOrFail($attrs['academic_result_id'])->author_assignment_id,
            'author_id' => fn ($attrs) => TeachingAssignment::findOrFail($attrs['author_assignment_id'])->user_id,
            'previous_score' => fn ($attrs) => AcademicResult::findOrFail($attrs['academic_result_id'])->score,
            'result_revision' => fn ($attrs) => AcademicResult::findOrFail($attrs['academic_result_id'])->revision,
            'proposed_score' => '15', 'reason' => 'Rectification fictive',
        ];
    }
}
