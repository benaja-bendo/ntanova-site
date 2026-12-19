<?php

namespace App\Models;

use Database\Factories\GovernanceCaseFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['reason', 'decision'])]
class GovernanceCase extends Model
{
    /** @use HasFactory<GovernanceCaseFactory> */
    use HasFactory, HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'decision' => 'encrypted', 'closed_at' => 'datetime'];
    }
}
