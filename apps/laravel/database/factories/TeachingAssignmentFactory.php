<?php

namespace Database\Factories;

use App\Models\AcademicGroup;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TeachingAssignment> */
class TeachingAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_group_id' => AcademicGroup::factory(),
            'user_id' => User::factory(),
            'membership_id' => fn ($attrs) => SchoolMembership::factory()->directeurDuSite(AcademicGroup::findOrFail($attrs['academic_group_id'])->campus),
            'assigned_by' => fn ($attrs) => SchoolMembership::findOrFail($attrs['membership_id'])->user_id,
            'subject' => 'Littérature', 'permissions' => ['appel'],
            'starts_at' => now()->subDay(), 'ends_at' => now()->addWeeks(2), 'invitation_expires_at' => now()->addDay(),
            'accepted_at' => now(),
        ];
    }
}
