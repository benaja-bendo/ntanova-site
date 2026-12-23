<?php

namespace App\Models;

use App\Enums\RubriquePublique;
use App\Models\Concerns\SuitAffichage;
use Database\Factories\PublicationAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property RubriquePublique $section
 * @property array<string,mixed> $payload
 * @property array{fonction:string,canal:string,nom:string|null,trace:string|null}|null $evidence
 * @property Carbon $agreed_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $published_at
 * @property Carbon|null $closed_at
 */
#[Hidden(['payload', 'evidence', 'answer', 'fingerprint'])]
class PublicationAgreement extends Model
{
    /** @use HasFactory<PublicationAgreementFactory> */
    use HasFactory, HasUuids, SuitAffichage {
        etat as private etatAffichage;
    }

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['diffuse', 'echec', 'constate'];

    public const EN_ATTENTE = ['soumis', 'verifie'];

    public const EN_LIGNE = ['diffuse', 'echec', 'constate'];

    public const ETATS = [
        'soumis' => 'À vérifier par NTanova', 'verifie' => 'Vérifié, en attente de publication',
        'diffuse' => 'Pas encore visible', 'echec' => 'Toujours pas visible', 'constate' => 'En ligne',
        'refuse' => 'Refusé', 'retire' => 'Accord retiré', 'remplace' => 'Remplacé',
    ];

    /** L'école l'a donné de vive voix, NTanova l'a noté. */
    public const NOTE = 'ntanova';

    protected $attributes = ['status' => 'soumis', 'source' => 'espace_ecole', 'revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'evidence' => 'encrypted:array', 'answer' => 'encrypted', 'section' => RubriquePublique::class,
            'agreed_at' => 'datetime', 'verified_at' => 'datetime', 'published_at' => 'datetime', 'confirmed_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<SchoolMembership,$this> */
    public function mandat(): BelongsTo
    {
        return $this->belongsTo(SchoolMembership::class, 'membership_id');
    }

    /** @param Builder<PublicationAgreement> $query */
    #[Scope]
    protected function affiches(Builder $query): void
    {
        $query->whereIn('status', self::EN_LIGNE)->whereNull('closed_at');
    }

    /** Noté par NTanova, il attend la réponse d'une école qui a maintenant un compte.
     * @param Builder<PublicationAgreement> $query */
    #[Scope]
    protected function aConfirmer(Builder $query): void
    {
        $query->where('source', self::NOTE)->whereNull('confirmed_at')->whereNull('closed_at')
            ->whereHas('campus', fn (Builder $site) => $site->whereExists(SchoolMembership::query()->ouvrentUnCompte()
                ->whereColumn('school_memberships.institution_id', 'campuses.institution_id')
                ->where(fn ($q) => $q->whereNull('school_memberships.campus_id')->orWhereColumn('school_memberships.campus_id', 'campuses.id'))));
    }

    /** NTanova l'a noté pour l'école : l'accord de l'école n'est pas passé par son espace. */
    public function note(): bool
    {
        return $this->source === self::NOTE;
    }

    public function attendEcole(): bool
    {
        return $this->note() && $this->confirmed_at === null && $this->closed_at === null && ! $this->expire();
    }

    /** Le jour du OUI, tel que la page le dit. */
    public function jour(): string
    {
        return $this->agreed_at->copy()->timezone('Africa/Brazzaville')->toDateString();
    }

    /** Une raison gardée par NTanova ne se montre pas à l'école, sauf si l'accord était devenu le sien. */
    public function raisonPourEcole(): ?string
    {
        return $this->note() && $this->confirmed_at === null ? null : $this->answer;
    }

    public function empreinte(): string
    {
        return hash_hmac('sha256', json_encode([$this->campus_id, $this->author_id, $this->membership_id,
            $this->membership_revision, $this->function_revision, $this->section->value, $this->edition,
            $this->source, $this->agreed_at->getTimestamp(), $this->payload, ...($this->note() ? [$this->evidence] : [])], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** Le dernier jour autorisé reste compris. Une ancienne édition sans date ne reçoit pas de durée arbitraire. */
    public function expire(): bool
    {
        return isset($this->payload['fin']) && $this->payload['fin'] < now('Africa/Brazzaville')->toDateString();
    }

    /** Passé son dernier jour, un accord quitte la page : il n'est plus ni « en ligne », ni à vérifier. */
    public function etat(bool $ecole = false): string
    {
        return match (true) {
            $this->expire() && ! $this->closed_at => 'Accord expiré',
            $this->note() && $this->status === 'verifie' => match (true) {
                $this->confirmed_at !== null => $ecole ? 'Confirmé, bientôt en ligne' : 'Confirmé par l’école, à publier',
                default => $ecole ? 'À confirmer' : 'Noté, pas encore publié',
            },
            $this->note() && $this->status === 'retire' && $this->published_at === null => 'Annulé avant publication',
            default => $this->etatAffichage($ecole),
        };
    }

    public function intact(): bool
    {
        return hash_equals($this->fingerprint, $this->empreinte());
    }

    /** @return list<string> */
    public function lignes(): array
    {
        return $this->intact() ? $this->section->lignes($this->payload) : [];
    }

    public function tracer(?User $acteur, string $geste): void
    {
        $trace = activity('accords')->performedOn($this)->event($geste);
        $acteur ? $trace->causedBy($acteur) : $trace->causedByAnonymous();
        $trace->withProperties(['rubrique' => $this->section->value, 'site' => $this->campus_id,
            'edition' => $this->edition, 'revision' => $this->revision])->log('Accord de publication');
    }

    public function clore(User $acteur, string $etat, ?string $motif = null): void
    {
        $this->status = $etat;
        $this->closed_at = now();
        $this->closed_by = $acteur->id;
        $this->answer = $motif;
        $this->revision++;
        $this->save();
        $this->tracer($acteur, $etat);
    }
}
