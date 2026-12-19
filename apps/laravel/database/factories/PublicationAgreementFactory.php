<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PublicationAgreement> */
class PublicationAgreementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'section' => 'telephone', 'edition' => 1, 'campus_id' => Campus::factory()->publiee(),
            'membership_id' => fn ($attrs) => SchoolMembership::factory()->directeurDuSite(Campus::findOrFail($attrs['campus_id'])),
            'author_id' => fn ($attrs) => SchoolMembership::findOrFail($attrs['membership_id'])->user_id,
            'membership_revision' => 1, 'payload' => ['numero' => '242000000000'], 'agreed_at' => now()];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PublicationAgreement $accord): void {
            $accord->fingerprint = $accord->empreinte();
        });
    }
}
