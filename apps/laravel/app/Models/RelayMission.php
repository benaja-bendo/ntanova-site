<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $closed_at
 */
class RelayMission extends Model
{
    use HasUuids;

    public const ETATS = [
        'ouverte' => 'Ouverte',
        'terminee' => 'Terminée (validée)',
        'impossible' => 'Je n’ai pas pu (non payée)',
        'annulee' => 'Annulée',
    ];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    /** @return BelongsTo<User,$this> */
    public function relais(): BelongsTo
    {
        return $this->belongsTo(User::class, 'relay_id');
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }
}
