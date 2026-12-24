<?php

namespace App\Models;

use Database\Factories\GovernanceCaseFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    /** @return BelongsTo<Institution,$this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }
}
