<?php

namespace App\Models;

use App\Enums\RoleEcole;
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

#[Fillable(['name', 'kind'])]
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

    /**
     * @return HasMany<SchoolMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }

    /**
     * Les établissements que ce compte peut voir (comme InstitutionPolicy::view) : ceux dont il dirige
     * tout l'établissement avec un mandat actif. Un établissement supprimé est exclu par la corbeille.
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Institution>  $query
     */
    #[Scope]
    protected function visiblesPar(Builder $query, User $user): void
    {
        $query->whereExists(
            SchoolMembership::query()
                ->open()
                ->where('user_id', $user->getKey())
                ->whereNull('campus_id')
                ->whereIn('role', [RoleEcole::Directeur, RoleEcole::ResponsableDePage])
                ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('id'))
        );
    }
}
