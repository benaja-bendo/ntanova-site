<?php

namespace App\Models;

use Database\Factories\CampusCycleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['campus_id', 'cycle'])]
class CampusCycle extends Model
{
    /** @use HasFactory<CampusCycleFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @param Builder<CampusCycle> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('retired_at'));
    }

    /** Un retrait du cycle retire de la lecture toutes les formations et tous les prix associés. */
    public static function cycleActif(string $table): Builder
    {
        return self::query()->actifs()->whereColumn('campus_cycles.campus_id', $table.'.campus_id')
            ->whereColumn('campus_cycles.cycle', $table.'.cycle');
    }
}
