<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PageProposal> */
class PageProposalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'request_id' => fn () => (string) Str::uuid(),
            'membership_id' => fn () => SchoolMembership::factory()->gestionnaire()->create()->id,
            'author_id' => fn (array $a) => SchoolMembership::findOrFail($a['membership_id'])->user_id,
            'campus_id' => fn (array $a) => SchoolMembership::findOrFail($a['membership_id'])->campus_id,
            'institution_id' => fn (array $a) => Campus::findOrFail($a['campus_id'])->institution_id,
            'shifts' => ['matin'],
            'base_version' => 0,
            'status' => 'envoyee',
            'revision' => 1,
        ];
    }
}
