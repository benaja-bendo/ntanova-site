<?php

namespace App\Models;

use App\Enums\PermissionEcole;
use App\Policies\InstitutionPolicy;
use Database\Factories\InstitutionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string|null $acronym
 * @property int|null $founded_year
 * @property string|null $website_url
 * @property string|null $facebook_url
 * @property bool $facebook_public
 */
#[Fillable(['name', 'kind', 'acronym', 'founded_year', 'website_url', 'facebook_url', 'facebook_public'])]
#[UsePolicy(InstitutionPolicy::class)]
class Institution extends Model
{
    /** @use HasFactory<InstitutionFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * @return HasMany<Campus, $this>
     */
    public function campuses(): HasMany
    {
        return $this->hasMany(Campus::class);
    }

    /** Deux écoles portent parfois le même nom : le lieu, ou les villes, disent de laquelle il s'agit. */
    public function nomEtLieux(): string
    {
        $sites = $this->campuses;
        $ou = $sites->count() === 1 ? $sites->first()->nomEtVille() : $sites->pluck('city')->filter()->unique()->sort()->take(3)->implode(', ');

        return $ou === '' ? $this->name : $this->name.' · '.$ou;
    }

    /** @return HasMany<CampusMedia, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(CampusMedia::class);
    }

    /**
     * @return HasMany<SchoolMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }

    /** @return HasMany<SchoolOwnership,$this> */
    public function titres(): HasMany
    {
        return $this->hasMany(SchoolOwnership::class);
    }

    /**
     * Les établissements que ce compte peut voir (comme InstitutionPolicy::view) : ceux dont il dirige
     * tout l'établissement avec un mandat actif. Un établissement supprimé est exclu par la corbeille.
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Institution>  $query
     */
    #[Scope]
    protected function visiblesPar(Builder $query, User $user, ?SchoolMembership $mandat = null, PermissionEcole $geste = PermissionEcole::ConsulterPage): void
    {
        $query->whereExists(
            SchoolMembership::query()
                ->autorise($user, $geste, $mandat)
                ->whereNull('campus_id')
                ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('id'))
        );
    }
}
