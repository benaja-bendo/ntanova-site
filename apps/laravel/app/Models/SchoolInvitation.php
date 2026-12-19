<?php

namespace App\Models;

use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Policies\SchoolInvitationPolicy;
use Database\Factories\SchoolInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Une invitation nominative à un mandat d'école. L'adresse (en minuscules) est la seule
 * qui puisse l'accepter ; aucun jeton n'existe : la personne retrouve l'invitation dans son compte.
 *
 * @property RoleEcole $role
 * @property StatutInvitation $status
 * @property CanalVerification|null $verification_channel
 * @property Carbon|null $verified_on
 * @property Carbon $expires_at
 * @property Carbon|null $takes_office_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $cancelled_at
 */
#[Fillable([
    'email', 'role', 'institution_id', 'campus_id', 'status', 'invited_by', 'verification_channel',
    'verified_on', 'verification_note', 'expires_at', 'accepted_at', 'accepted_by', 'membership_id',
    'cancelled_at', 'cancelled_by', 'inviter_membership_id', 'from_administration',
])]
#[UsePolicy(SchoolInvitationPolicy::class)]
class SchoolInvitation extends Model
{
    /** @use HasFactory<SchoolInvitationFactory> */
    use HasFactory, HasUuids;

    /** Durée de validité d'une invitation, en jours. */
    public const VALIDITE_EN_JOURS = 14;

    /** @return BelongsTo<SchoolFunction,$this> */
    public function fonction(): BelongsTo
    {
        return $this->belongsTo(SchoolFunction::class, 'school_function_id');
    }

    public function libelle(): string
    {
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
            'from_administration' => 'boolean',
            'role' => RoleEcole::class,
            'status' => StatutInvitation::class,
            'verification_channel' => CanalVerification::class,
            'verified_on' => 'date',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime', 'takes_office_at' => 'datetime', 'succession_cancelled_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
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
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<SchoolMembership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(SchoolMembership::class);
    }

    /**
     * Une invitation échue est une invitation expirée, même avant que la commande ne la marque.
     */
    public function isExpired(): bool
    {
        return $this->status === StatutInvitation::Expiree
            || ($this->status === StatutInvitation::EnAttente && ! $this->expires_at->isFuture());
    }

    public function isPending(): bool
    {
        return $this->status === StatutInvitation::EnAttente && ! $this->isExpired();
    }

    /**
     * L'état qu'une personne doit lire : une invitation échue est « expirée ».
     */
    public function effectiveStatus(): StatutInvitation
    {
        return $this->isExpired() ? StatutInvitation::Expiree : $this->status;
    }

    /**
     * Les invitations en attente et non échues.
     *
     * @param  Builder<SchoolInvitation>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), StatutInvitation::EnAttente->value)
            ->where($this->qualifyColumn('expires_at'), '>', now());
    }

    /**
     * Les invitations en attente que la date limite a dépassées, pas encore marquées.
     *
     * @param  Builder<SchoolInvitation>  $query
     */
    #[Scope]
    protected function overdue(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), StatutInvitation::EnAttente->value)
            ->where($this->qualifyColumn('expires_at'), '<=', now());
    }

    /**
     * Les invitations adressées à cette adresse (comparée sans casse).
     *
     * @param  Builder<SchoolInvitation>  $query
     */
    #[Scope]
    protected function addressedTo(Builder $query, string $email, ?string $destinataire = null): void
    {
        if ($destinataire !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('recipient_id')->orWhere('recipient_id', $destinataire));
        }
        $query->whereRaw('lower('.$this->qualifyColumn('email').') = ?', [Str::lower(trim($email))]);
    }

    /**
     * Les invitations dont l'établissement n'est pas supprimé et dont le site, s'il y en a un, est actif.
     *
     * @param  Builder<SchoolInvitation>  $query
     */
    #[Scope]
    protected function onActivePerimeter(Builder $query): void
    {
        $query->whereHas('institution', fn (Builder $etablissement) => $etablissement->withoutTrashed())
            ->where(function (Builder $lieu): void {
                $lieu->whereNull($this->qualifyColumn('campus_id'))
                    ->orWhereHas('campus', fn (Builder $site) => $site->active())
                    ->orWhere(fn ($q) => $q->where('role', RoleEcole::Directeur)->whereIn('campus_id', Campus::query()->ouvert()->select('id')));
            });
    }

    /**
     * Celles qu'un directeur gère : les invitations de gestionnaire de page dans son périmètre
     * (tout l'établissement s'il le dirige, un seul site sinon), établissement non supprimé.
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<SchoolInvitation>  $query
     */
    #[Scope]
    protected function managedBy(Builder $query, User $user, ?SchoolMembership $actif = null): void
    {
        $query->where($this->qualifyColumn('role'), RoleEcole::GestionnaireDePage->value)
            ->whereHas('institution', fn (Builder $etablissement) => $etablissement->withoutTrashed())
            ->whereExists(
                SchoolMembership::query()
                    ->open()
                    ->where('user_id', $user->getKey())
                    ->where('role', RoleEcole::Directeur->value)
                    ->when($actif, fn ($query) => $query->whereKey($actif->id))
                    ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('institution_id'))
                    ->where(function (Builder $mandat) use ($query): void {
                        $mandat->whereNull('school_memberships.campus_id')
                            ->orWhereColumn('school_memberships.campus_id', $query->qualifyColumn('campus_id'));
                    })
            );
    }
}
