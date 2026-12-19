<?php

namespace Database\Factories;

use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\ArchiveGrant;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ArchiveGrant> */
class ArchiveGrantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_link_id' => function () {
                $inscription = Enrollment::factory()->create(['closed_at' => now()]);
                $direction = SchoolMembership::factory()->directeurDuSite($inscription->campus)->create();

                return AcademicLink::factory()->verifie($inscription, $direction)->create(['status' => 'termine', 'revoked_at' => now()])->id;
            },
            'enrollment_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->enrollment_id,
            'user_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->user_id,
            'membership_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->membership_id,
            'granted_by' => fn ($attrs) => SchoolMembership::findOrFail($attrs['membership_id'])->user_id,
            'academic_document_id' => fn ($attrs) => AcademicDocument::factory()->for(Enrollment::findOrFail($attrs['enrollment_id']), 'inscription'),
            'granted_at' => now(), 'expires_at' => now()->addWeek(),
        ];
    }
}
