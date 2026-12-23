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
 * @property Carbon $agreed_at
 * @property Carbon|null $published_at
 * @property Carbon|null $closed_at
 */
#[Hidden(['payload', 'answer', 'fingerprint'])]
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

    protected $attributes = ['status' => 'soumis', 'source' => 'espace_ecole', 'revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'answer' => 'encrypted', 'section' => RubriquePublique::class,
            'agreed_at' => 'datetime', 'verified_at' => 'datetime', 'published_at' => 'datetime', 'closed_at' => 'datetime'];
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

    public function empreinte(): string
    {
        return hash_hmac('sha256', json_encode([$this->campus_id, $this->author_id, $this->membership_id,
            $this->membership_revision, $this->function_revision, $this->section->value, $this->edition,
            $this->source, $this->agreed_at->getTimestamp(), $this->payload], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** Le dernier jour autorisé reste compris. Une ancienne édition sans date ne reçoit pas de durée arbitraire. */
    public function expire(): bool
    {
        return isset($this->payload['fin']) && $this->payload['fin'] < now('Africa/Brazzaville')->toDateString();
    }

    /** Passé son dernier jour, un accord quitte la page : il n'est plus ni « en ligne », ni à vérifier. */
    public function etat(bool $ecole = false): string
    {
        return $this->expire() && ! $this->closed_at ? 'Accord expiré' : $this->etatAffichage($ecole);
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
