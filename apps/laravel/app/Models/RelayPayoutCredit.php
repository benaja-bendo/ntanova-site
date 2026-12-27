<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * L'origine, le relecteur et l'instant de l'ancien site ne s'écrivent que par la reprise des données.
 *
 * @property Carbon $earned_on
 * @property Carbon|null $cancelled_at
 */
class RelayPayoutCredit extends Model
{
    use HasUuids;

    public const GENRES = [
        'releve' => 'Relevé accepté',
        'mission' => 'Visite faite',
        'hors_application' => 'Travail hors application',
    ];

    /** Calculé par l'ancien site : `source_id` vise alors un relevé repris (`field_submissions`), et personne ne l'a signé. */
    public const CALCUL_ANCIEN = 'supabase_submission';

    /** Noté à la main sur l'ancien site, par la personne que garde `recorded_by`. */
    public const MANUEL_ANCIEN = 'supabase_manual';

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
