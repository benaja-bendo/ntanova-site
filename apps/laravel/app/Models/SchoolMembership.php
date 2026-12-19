<?php

namespace App\Models;

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use Database\Factories\SchoolMembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un mandat relie un compte, un rôle d'école, un établissement et, selon le rôle, un site.
 * Un site vide désigne tout l'établissement.
 *
 * @property RoleEcole $role
 * @property StatutMandat $status
 * @property Carbon $granted_at
 * @property Carbon $status_changed_at
 * @property Carbon|null $revoked_at
 */
#[Fillable(['user_id', 'institution_id', 'campus_id', 'role', 'status', 'granted_by', 'granted_at', 'status_changed_at', 'revoked_at'])]
class SchoolMembership extends Model
{
    /** @use HasFactory<SchoolMembershipFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'can_authorize_public_phone' => 'boolean',
            'role' => RoleEcole::class,
            'status' => StatutMandat::class,
            'granted_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Campus, $this>
     */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function disponibles(Builder $query, User $compte): void
    {
        $query->open()->where('user_id', $compte->getKey())
            ->whereHas('institution', fn (Builder $ecole) => $ecole->withoutTrashed())
            ->where(function (Builder $lieu): void {
                $lieu->whereNull('campus_id')->orWhereHas('campus', fn (Builder $site) => $site->ouvert());
            });
    }

    /**
     * Seul un mandat actif donne des droits : un mandat suspendu ou retiré n'en donne aucun.
     *
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), StatutMandat::Actif->value);
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function autorise(Builder $query, User $compte, PermissionEcole $geste, ?self $mandat = null): void
    {
        $query->open()->where($this->qualifyColumn('user_id'), $compte->getKey())
            ->whereIn($this->qualifyColumn('role'), $geste->roles());
        if ($mandat !== null) {
            $query->whereKey($mandat->getKey());
        }
    }

    /**
     * Les mandats qui couvrent ce site : celui du site, ou celui d'un directeur de tout l'établissement.
     *
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function covering(Builder $query, Campus $campus): void
    {
        $query->where($this->qualifyColumn('institution_id'), $campus->institution_id)
            ->where(function (Builder $query) use ($campus): void {
                $query->where($this->qualifyColumn('campus_id'), $campus->getKey())
                    ->orWhereNull($this->qualifyColumn('campus_id'));
            });
    }

    /**
     * Les mandats de direction portés par tout l'établissement (sans site).
     *
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function directingInstitution(Builder $query, Institution $institution): void
    {
        $query->where($this->qualifyColumn('institution_id'), $institution->getKey())
            ->whereNull($this->qualifyColumn('campus_id'))
            ->where($this->qualifyColumn('role'), RoleEcole::Directeur->value);
    }
}
