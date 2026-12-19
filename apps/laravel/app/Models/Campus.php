<?php

namespace App\Models;

use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Policies\CampusPolicy;
use Database\Factories\CampusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Publication $publication
 * @property Carbon|null $retired_at
 */
#[Fillable(['institution_id', 'label', 'publication', 'retired_at'])]
#[UsePolicy(CampusPolicy::class)]
class Campus extends Model
{
    /** @use HasFactory<CampusFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $attributes = ['private_status' => 'ouvert'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'publication' => Publication::class,
            'retired_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @param Builder<Campus> $query */
    #[Scope]
    protected function ouvert(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('deleted_at'))
            ->where($this->qualifyColumn('private_status'), 'ouvert')
            ->whereHas('institution');
    }

    /**
     * Pour les gestes de vitrine uniquement. Un site actif n'est ni dans la corbeille ni retiré (un brouillon est actif).
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->ouvert()
            ->where($this->qualifyColumn('publication'), '!=', Publication::Retiree->value);
    }

    /**
     * Les sites que ce compte peut voir (comme CampusPolicy::view) : sites actifs d'un établissement
     * non supprimé, couverts par un mandat actif de site, ou de direction de tout l'établissement.
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function visiblesPar(Builder $query, User $user): void
    {
        $query->active()
            ->whereExists(
                SchoolMembership::query()
                    ->open()
                    ->where('user_id', $user->getKey())
                    ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('institution_id'))
                    ->where(function (Builder $mandat) use ($query): void {
                        $mandat->whereColumn('school_memberships.campus_id', $query->qualifyColumn('id'))
                            ->orWhere(function (Builder $etablissement): void {
                                $etablissement->whereNull('school_memberships.campus_id')
                                    ->whereIn('school_memberships.role', [RoleEcole::Directeur, RoleEcole::ResponsableDePage]);
                            });
                    })
            );
    }

    /**
     * Les sites sur lesquels ce compte peut inviter un gestionnaire de page : sites actifs d'un
     * établissement non supprimé, couverts par un mandat actif de directeur (de tout l'établissement ou du site).
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function directedBy(Builder $query, User $user): void
    {
        $query->active()
            ->whereExists(
                SchoolMembership::query()
                    ->open()
                    ->where('user_id', $user->getKey())
                    ->where('role', RoleEcole::Directeur->value)
                    ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('institution_id'))
                    ->where(function (Builder $mandat) use ($query): void {
                        $mandat->whereNull('school_memberships.campus_id')
                            ->orWhereColumn('school_memberships.campus_id', $query->qualifyColumn('id'));
                    })
            );
    }

    /**
     * Le nom à afficher : le libellé du site, sinon un nom neutre (jamais l'identifiant).
     */
    public function displayName(): string
    {
        return $this->label ?? 'Site sans nom';
    }

    public function isActive(): bool
    {
        return ! $this->trashed() && $this->publication !== Publication::Retiree && $this->private_status === 'ouvert' && $this->institution()->exists();
    }

    /**
     * @return HasMany<SchoolMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }
}
