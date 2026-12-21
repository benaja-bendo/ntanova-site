<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $paid_on
 * @property Carbon|null $cancelled_at
 */
class RelayPayoutTransfer extends Model
{
    use HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['paid_on' => 'date', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<User,$this> */
    public function relais(): BelongsTo
    {
        return $this->belongsTo(User::class, 'relay_id');
    }

    /** @param Builder<RelayPayoutTransfer> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('cancelled_at'));
    }
}
