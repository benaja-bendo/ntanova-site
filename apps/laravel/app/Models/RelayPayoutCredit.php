<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $earned_on
 * @property Carbon|null $cancelled_at
 */
class RelayPayoutCredit extends Model
{
    use HasUuids;

    public const GENRES = [
        'releve' => 'Relevé accepté',
        'mission' => 'Mission validée',
        'hors_application' => 'Travail hors application',
    ];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['earned_on' => 'date', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<User,$this> */
    public function relais(): BelongsTo
    {
        return $this->belongsTo(User::class, 'relay_id');
    }

    /** @param Builder<RelayPayoutCredit> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('cancelled_at'));
    }
}
