<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\AcademicLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property list<array{texte:string,auteur:string}> $dialogue
 * @property Carbon|null $invitation_expires_at
 */
#[Hidden(['dialogue', 'reference', 'request_key'])]
class AcademicLink extends Model
{
    /** @use HasFactory<AcademicLinkFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['reference' => 'encrypted', 'dialogue' => 'encrypted:array', 'invitation_expires_at' => 'datetime', 'verified_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'campus_id');
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Enrollment,$this> */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }

    /** @return BelongsTo<SchoolMembership,$this> */
    public function mandat(): BelongsTo
    {
        return $this->belongsTo(SchoolMembership::class, 'membership_id');
    }

    /** @return HasOne<FamilyAuthorization,$this> */
    public function autorisationFamiliale(): HasOne
    {
        return $this->hasOne(FamilyAuthorization::class)->whereNull('superseded_at');
    }

    public const ETATS = ['demande' => 'Demande reçue', 'precision' => 'Précision demandée', 'invitation' => 'Invitation à accepter',
        'actif' => 'Lien vérifié', 'refuse' => 'Demande refusée', 'retire' => 'Lien retiré', 'suspendu' => 'Lien suspendu', 'termine' => 'Inscription terminée'];

    public const ATTENTE = ['demande', 'precision', 'invitation'];

    public const OUVERTS = ['demande', 'precision', 'invitation', 'actif', 'suspendu'];

    public const METHODES = ['dossier_presence' => 'Entretien sur place et contrôle du dossier',
        'dossier_appel' => 'Appel à un contact du dossier déjà vérifié'];

    protected $attributes = ['status' => 'demande', 'revision' => 1, 'kind' => 'etudiant'];

    public static function cle(string $reference): string
    {
        return hash_hmac('sha256', strtoupper(trim($reference)), config('app.key'));
    }

    /** @param Builder<AcademicLink> $query */
    #[Scope]
    protected function courants(Builder $query, User $personne, string $role = 'etudiant'): void
    {
        $query->where('user_id', $personne->id)->actifs($role);
    }

    /** Les accès ouverts aujourd'hui, toutes personnes confondues : à compter, jamais à montrer.
     * @param  Builder<AcademicLink>  $query
     */
    #[Scope]
    protected function actifs(Builder $query, string $role): void
    {
        if (! ServicesScolaires::actif($role) || ! in_array($role, ['etudiant', 'famille'], true)) {
            $query->whereRaw('false');

            return;
        }
        $query->where('kind', $role)->where('status', 'actif')->whereNull('revoked_at')
            ->whereHas('inscription', fn ($inscription) => $inscription->enCours());
        if ($role === 'famille') {
            $query->whereHas('autorisationFamiliale', fn ($a) => $a->enCours());
        }
    }

    /** @param Builder<AcademicLink> $query */
    #[Scope]
    protected function anciens(Builder $query): void
    {
        $query->where('kind', 'etudiant')->whereNotNull('accepted_at')->whereNotNull('verified_at')
            ->whereIn('status', ['termine', 'actif'])->whereHas('inscription', fn ($i) => $i->terminees())
            ->whereHas('campus', fn ($site) => $site->ouvert());
    }

    public function invitationEchue(): bool
    {
        return $this->status === 'invitation' && ! $this->invitation_expires_at?->isFuture();
    }

    public function tracer(?User $acteur, string $geste): void
    {
        activity('scolarite')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['revision' => $this->revision, 'etat' => $this->status, 'type' => $this->kind])->log('Lien avec une inscription');
    }

    public function retirer(?User $acteur, string $etat = 'retire'): void
    {
        $this->status = $etat;
        $this->revoked_at = now();
        $this->revision++;
        $this->save();
        $this->tracer($acteur, $etat);
    }
}
