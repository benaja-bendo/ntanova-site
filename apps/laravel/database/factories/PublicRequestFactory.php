<?php

namespace Database\Factories;

use App\Models\PublicRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PublicRequest> */
class PublicRequestFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (array $etats): string => PublicRequest::reference($etats['kind']),
            'kind' => 'contact', 'reply_channel' => 'non', 'reply_state' => 'non_demandee',
            'received_at' => now(), 'notice_due_at' => now(),
            'versions' => [1 => ['content' => ['origine' => 'direct', 'message' => 'Question fictive', 'reponse' => 'non'], 'received_at' => now()->toIso8601String(), 'late' => false]],
            'handling' => ['events' => []],
        ];
    }
}
