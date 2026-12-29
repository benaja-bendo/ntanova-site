<?php

namespace App\Models;

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Support\ServicesScolaires;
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
 * @property string|null $school_function_id
 * @property RoleEcole $role
 * @property StatutMandat $status
 * @property Carbon $granted_at
 * @property Carbon $status_changed_at
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $revoked_at
 */
#[Fillable(['user_id', 'institution_id', 'campus_id', 'role', 'status', 'granted_by', 'granted_at', 'status_changed_at', 'revoked_at'])]
class SchoolMembership extends Model
{
    /** @use HasFactory<SchoolMembershipFactory> */
    use HasFactory, HasUuids;

    protected $attributes = ['revision' => 1];

    /** Session d'intervention admin attachée à un mandat virtuel (jamais persisté dans school_memberships). */
    public ?AdminIntervention $intervention = null;

    public function estIntervention(): bool
    {
        return $this->intervention !== null;
    }

    public function etatLisible(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'Retiré',
            $this->ends_at && ! $this->ends_at->isFuture() => 'Échu',
            $this->status === StatutMandat::Suspendu => 'Suspendu',
            $this->starts_at?->isFuture() => 'À venir',
            default => 'Actif',
        };
    }

    /** Sans ce mandat, plus personne ne dirige ce lieu aujourd'hui. Une direction à venir ne compte pas encore. */
    public function seuleDirection(): bool
    {
        return $this->role === RoleEcole::Directeur && $this->etatLisible() === 'Actif'
            && ! self::query()->open()->where('role', RoleEcole::Directeur)->where('institution_id', $this->institution_id)->whereKeyNot($this->id)
                ->where(fn ($q) => $q->whereNull('campus_id')->when($this->campus_id, fn ($lieu) => $lieu->orWhere('campus_id', $this->campus_id)))->exists();
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function equipe(Builder $query, self $direction): void
    {
        $query->where('institution_id', $direction->institution_id)->where('user_id', '!=', $direction->user_id)
            ->whereIn('role', [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage, RoleEcole::Personnel])
            ->when($direction->campus_id, fn ($q) => $q->where('campus_id', $direction->campus_id))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereIn('campus_id', Campus::query()->ouvert()->select('id')));
    }

    /** @return BelongsTo<SchoolFunction,$this> */
    public function fonction(): BelongsTo
    {
        return $this->belongsTo(SchoolFunction::class, 'school_function_id');
    }

    public function libelle(): string
    {
        if ($this->estIntervention()) {
            return $this->intervention->estSupport() ? 'Support NTanova' : 'Administration NTanova';
        }

        return $this->fonction->name ?? $this->role->libelle();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'can_authorize_public_phone' => 'boolean',
            'can_answer_enquiries' => 'boolean',
            'role' => RoleEcole::class,
            'status' => StatutMandat::class,
            'granted_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'revoked_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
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
        $query->enCours()->where($this->qualifyColumn('status'), StatutMandat::Actif->value);
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function enCours(Builder $query): void
    {
        $debut = $this->qualifyColumn('starts_at');
        $fin = $this->qualifyColumn('ends_at');
        $instant = now();
        $query->whereNull($this->qualifyColumn('revoked_at'))
            ->where(fn ($q) => $q->whereNull($debut)->orWhere($debut, '<=', $instant))
            ->where(fn ($q) => $q->whereNull($fin)->orWhere($fin, '>', $instant));
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function direction(Builder $query, string $ecole, ?string $site): void
    {
        $query->where('institution_id', $ecole)->where('campus_id', $site)->where('role', RoleEcole::Directeur);
    }

    /** Ni retiré ni échu : suspendu ou à venir, le poste reste pris.
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function nonEchus(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('revoked_at'))
            ->where(fn ($q) => $q->whereNull($this->qualifyColumn('ends_at'))->orWhere($this->qualifyColumn('ends_at'), '>', now()));
    }

    /** Un siège est vacant si un ancien titulaire est parti sans successeur déjà en fonction.
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function vacances(Builder $query): void
    {
        $query->where('role', RoleEcole::Directeur)->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNotNull('revoked_at')->orWhere('ends_at', '<=', now()))
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('school_memberships as actuel')
                    ->whereColumn('actuel.institution_id', 'school_memberships.institution_id')
                    ->whereRaw('actuel.campus_id is not distinct from school_memberships.campus_id')
                    ->where('actuel.role', RoleEcole::Directeur)->whereNull('actuel.revoked_at')
                    ->where(fn ($r) => $r->whereNull('actuel.starts_at')->orWhere('actuel.starts_at', '<=', now()))
                    ->where(fn ($r) => $r->whereNull('actuel.ends_at')->orWhere('actuel.ends_at', '>', now()));
            });
    }

    /** @param Builder<SchoolMembership> $query */
    #[Scope]
    protected function autorise(Builder $query, User $compte, PermissionEcole $geste, ?self $mandat = null): void
    {
        if ((str_starts_with($geste->value, 'dossier.') && ! ServicesScolaires::actif()) ||
            ($geste === PermissionEcole::GererArchives && ! ServicesScolaires::actif('archives')) ||
            ($geste === PermissionEcole::AffecterProfesseur && ! ServicesScolaires::actif('professeur'))) {
            $query->whereRaw('false');

            return;
        }
        $query->open()->where($this->qualifyColumn('user_id'), $compte->getKey())->permet($geste);
        if ($mandat !== null) {
            $query->whereKey($mandat->getKey());
        }
    }

    /** Un accès suspendu ou à venir reste un compte ; un accès retiré ou terminé, non.
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function ouvrentUnCompte(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('revoked_at'))
            ->where(fn ($q) => $q->whereNull($this->qualifyColumn('ends_at'))->orWhere($this->qualifyColumn('ends_at'), '>', now()));
    }

    /** Ceux dont le rôle, une délégation ou la fonction donne ce droit.
     * @param  Builder<SchoolMembership>  $query
     */
    #[Scope]
    protected function permet(Builder $query, PermissionEcole $geste): void
    {
        $query->where(function (Builder $choix) use ($geste): void {
            $choix->whereIn($this->qualifyColumn('role'), $geste->roles());
            if ($geste === PermissionEcole::AutoriserTelephone) {
                $choix->orWhere(fn ($q) => $q->whereIn($this->qualifyColumn('role'), [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage])
                    ->where($this->qualifyColumn('can_authorize_public_phone'), true));
            }
            if ($geste === PermissionEcole::RepondreQuestions) {
                $choix->orWhere(fn ($q) => $q->whereIn($this->qualifyColumn('role'), [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage])
                    ->where($this->qualifyColumn('can_answer_enquiries'), true));
            }
            if (isset(SchoolFunction::DROITS[$geste->value])) {
                $choix->orWhere(fn ($q) => $q->where($this->qualifyColumn('role'), RoleEcole::Personnel)
                    ->whereIn($this->qualifyColumn('school_function_id'), SchoolFunction::query()
                        ->whereColumn('school_functions.institution_id', $this->qualifyColumn('institution_id'))
                        ->where(fn ($lieu) => $lieu->whereNull('school_functions.campus_id')->orWhereColumn('school_functions.campus_id', $this->qualifyColumn('campus_id')))
                        ->whereJsonContains('permissions', $geste->value)->select('school_functions.id')));
            }
        });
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

    /** La même portée que « covering », pour le site que lit la requête autour.
     * @param  Builder<SchoolMembership>  $query */
    #[Scope]
    protected function couvrantLeSiteLu(Builder $query): void
    {
        $query->whereColumn($this->qualifyColumn('institution_id'), 'campuses.institution_id')
            ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('campus_id'))->orWhereColumn($this->qualifyColumn('campus_id'), 'campuses.id'));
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
