<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use Illuminate\Database\Eloquent\Attributes\Connection;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un établissement tel que le public le voit : celui d'au moins un campus publié. Le rôle de lecture ne lit pas la table
 * `institutions` (ses règles de ligne ne s'ouvrent qu'aux rôles de l'API) : l'établissement se lit donc dans la même
 * projection que ses campus, une ligne par établissement (`distinct`). Un établissement sans campus publié n'existe pas
 * ici, comme pour `institution_publiee()` dans la base.
 *
 * @property string $institution_id
 * @property string $institution_name
 * @property string $kind
 * @property-read Collection<int, Campus> $campus
 */
#[Connection('annuaire')]
#[Table('public_campuses', key: 'institution_id', keyType: 'string', incrementing: false, timestamps: false)]
final class Etablissement extends Model
{
    use LectureSeule;

    public const array COLONNES = ['institution_id', 'institution_name', 'kind'];

    /** @return HasMany<Campus, $this> */
    public function campus(): HasMany
    {
        return $this->hasMany(Campus::class, 'institution_id', 'institution_id');
    }

    protected static function booted(): void
    {
        self::addGlobalScope('une ligne par établissement', fn (Builder $requete) => $requete->select(self::COLONNES)->distinct());
    }
}
