<?php

namespace Database\Factories;

use App\Actions\Formations\ContenuFormation;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ProgramProposal> */
class ProgramProposalFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'request_id' => (string) Str::uuid(),
            'campus_id' => Campus::factory()->publiee()->state(['public_number' => fake()->unique()->numberBetween(100000, 999999), 'public_slug' => 'test']),
            'institution_id' => fn (array $a) => Campus::findOrFail($a['campus_id'])->institution_id,
            'membership_id' => fn (array $a) => SchoolMembership::factory()->directeurDuSite(Campus::findOrFail($a['campus_id']))->create()->id,
            'author_id' => fn (array $a) => SchoolMembership::findOrFail($a['membership_id'])->user_id,
            'confirmed_by' => fn (array $a) => $a['author_id'], 'membership_revision' => 1,
            'operation' => 'creer', 'base_version' => 0, 'status' => 'envoyee', 'proposed_at' => now(),
            'payload' => function (array $a): array {
                $site = Campus::findOrFail($a['campus_id']);
                CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);

                return app(ContenuFormation::class)->preparer($site, 'creer', null, null, [
                    'titre' => 'Anglais du soir', 'cycle' => 'autre_formation', 'date' => ContenuFormation::jour(),
                ]);
            },
        ];
    }
}
