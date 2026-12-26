<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\TeachingAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property list<string> $permissions
 * @property Carbon $invitation_expires_at
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 */
class TeachingAssignment extends Model
{
    /** @use HasFactory<TeachingAssignmentFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['permissions' => 'array', 'invitation_expires_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<AcademicGroup,$this> */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(AcademicGroup::class, 'academic_group_id');
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<SchoolMembership,$this> */
    public function mandat(): BelongsTo
    {
        return $this->belongsTo(SchoolMembership::class, 'membership_id');
    }

    public const DROITS = [
        'appel' => 'Faire l’appel du jour',
        'saisir' => 'Saisir un résultat en brouillon',
        'publier' => 'Communiquer un résultat à ses destinataires',
        'corriger' => 'Proposer une correction',
        'valider' => 'Statuer sur les corrections proposées par un autre professeur',
    ];

    protected $attributes = ['revision' => 1];

    /** @param Builder<TeachingAssignment> $query */
    #[Scope]
    protected function enCours(Builder $query): void
    {
        if (! ServicesScolaires::actif('professeur')) {
            $query->whereRaw('false');

            return;
        }
        $query->whereNotNull('accepted_at')->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->whereHas('groupe.campus', fn ($site) => $site->ouvert());
    }

    /** Une affectation à laquelle répondre, active ou à venir.
     * @param  Builder<TeachingAssignment>  $query
     */
    #[Scope]
    protected function ouvertes(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('ends_at', '>', now())->whereHas('groupe.campus.institution')
            ->where(fn (Builder $q) => $q->whereNotNull('accepted_at')->orWhere('invitation_expires_at', '>', now()));
    }

    /** Une correction demande une seconde personne qui enseigne le même cours. */
    public function aUnSecondProfesseur(): bool
    {
        return self::query()->enCours()->where('academic_group_id', $this->academic_group_id)->where('subject', $this->subject)
            ->where('user_id', '!=', $this->user_id)->whereJsonContains('permissions', 'valider')->exists();
    }

    public function permet(string $geste): bool
    {
        return isset(self::DROITS[$geste]) && in_array($geste, $this->permissions, true);
    }

    public function invitationDisponible(): bool
    {
        return ! $this->accepted_at && ! $this->revoked_at && $this->invitation_expires_at->isFuture()
            && $this->mandat()->open()->exists() && $this->groupe->campus()->ouvert()->exists();
    }

    /** En cours aujourd'hui, dans un lieu ouvert : la même règle que « enCours », sur un cours déjà lu. */
    public function ouvert(): bool
    {
        return $this->accepted_at !== null && $this->revoked_at === null && ! $this->starts_at->isFuture() && $this->ends_at->isFuture()
            && $this->groupe->campus()->ouvert()->exists();
    }

    public function etat(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'Cours retiré',
            ! $this->ends_at->isFuture() => 'Cours terminé',
            ! $this->accepted_at && ! $this->invitationDisponible() => 'Invitation indisponible',
            ! $this->accepted_at => 'Invitation en attente',
            $this->starts_at->isFuture() => 'Acceptée, à venir',
            default => 'En cours',
        };
    }

    public function retirer(?User $acteur): void
    {
        $this->revoked_at = now();
        $this->revision++;
        $this->save();
        $this->tracer($acteur, 'retirer');
    }

    public function tracer(?User $acteur, string $geste): void
    {
        activity('scolarite')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['revision' => $this->revision, 'mandat' => $this->membership_id])->log('Affectation à un cours');
    }
}
