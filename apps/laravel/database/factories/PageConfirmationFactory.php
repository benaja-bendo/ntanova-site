<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PageConfirmation> */
class PageConfirmationFactory extends Factory
{
    public function definition(): array
    {
        return ['campus_id' => Campus::factory()->publiee(), 'confirmed_at' => now(), 'fingerprint' => fake()->sha256(),
            'page_fingerprint' => fn (array $attrs): string => $attrs['fingerprint'],
            'membership_id' => fn ($attrs) => SchoolMembership::factory()->directeurDuSite(Campus::findOrFail($attrs['campus_id']))];
    }
}
