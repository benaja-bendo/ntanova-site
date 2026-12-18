<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use Illuminate\Database\Eloquent\Attributes\Connection;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un campus publié, lu dans la projection `public.public_campuses` (vue du propriétaire, `security_barrier`) : la base
 * n'y laisse que les campus publiés et choisit ses colonnes. Laravel en lit moins encore : celles de COLONNES, que le rôle
 * de lecture est seul à pouvoir voir (`outils/recette/donnees-laravel.mjs`).
 *
 * @property string $id
 * @property string $institution_id
 * @property ?string $label
 * @property string $slug
 * @property int $public_number
 * @property list<string> $division_slugs
 * @property list<string> $division_names
 * @property ?float $latitude
 * @property ?float $longitude
 * @property list<string> $shifts
 * @property-read Etablissement $etablissement
 */
#[Connection('annuaire')]
#[Table('public_campuses', keyType: 'string', incrementing: false, timestamps: false)]
final class Campus extends Model
{
    use LectureSeule;

    /** Les colonnes lues, et aucune autre : un `select *` serait refusé par la base. */
    public const array COLONNES = [
        'id', 'institution_id', 'label', 'slug', 'public_number', 'division_slugs', 'division_names', 'latitude', 'longitude', 'shifts',
    ];

    /** @return BelongsTo<Etablissement, $this> */
    public function etablissement(): BelongsTo
    {
        return $this->belongsTo(Etablissement::class, 'institution_id', 'institution_id');
    }

    protected static function booted(): void
    {
        self::addGlobalScope('colonnes publiques', fn (Builder $requete) => $requete->select(self::COLONNES));
    }

    protected function casts(): array
    {
        return [
            'public_number' => 'integer',
            'division_slugs' => ListePostgres::class,
            'division_names' => ListePostgres::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'shifts' => ListePostgres::class,
        ];
    }
}
