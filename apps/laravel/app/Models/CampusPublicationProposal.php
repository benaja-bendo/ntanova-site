<?php

namespace App\Models;

use App\Models\Concerns\SuitAffichage;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property array<string,mixed> $snapshot
 * @property bool $founder_exception
 * @property Carbon|null $source_date
 * @property Carbon|null $decided_at
 * @property Carbon|null $published_at
 */
#[Hidden(['source_reference', 'reason', 'snapshot', 'author_id'])]
class CampusPublicationProposal extends Model
{
    use HasUuids, SuitAffichage;

    public const ORIGINES = [
        'relais' => 'Relevé ou correction de relais',
        'fondateur' => 'Recherche documentée du fondateur',
        'declaration_ecole' => 'Déclaration d’une école',
        'signalement' => 'Signalement vérifié d’un visiteur',
        'institutionnel' => 'Référence institutionnelle documentée',
    ];

    public const ETATS = [
        'preparee' => 'Version préparée (non publique)',
        'acceptee' => 'Acceptée, en attente de publication',
        'publiee' => 'Pas encore visible',
        'echec' => 'Toujours pas visible',
        'constatee' => 'En ligne',
        'refusee' => 'Refusée',
        'retiree' => 'Retirée',
        'remplacee' => 'Version remplacée ou retirée',
    ];

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['publiee', 'echec', 'constatee'];

    public const OUVERTES = ['preparee', 'acceptee'];

    public const A_VERIFIER = ['publiee', 'echec'];

    protected $attributes = ['revision' => 1, 'founder_exception' => false];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'founder_exception' => 'boolean',
            'source_reference' => 'encrypted',
            'source_date' => 'date',
            'reason' => 'encrypted',
            'snapshot' => 'encrypted:array',
            'decided_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<Institution, $this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @param Builder<CampusPublicationProposal> $query */
    #[Scope]
    protected function ouvertes(Builder $query): void
    {
        $query->whereIn('status', self::OUVERTES);
    }

    public function tracer(?User $acteur, string $geste): void
    {
        $journal = activity('page')->performedOn($this)->event($geste)
            ->withProperties([
                'site' => $this->campus_id,
                'version' => $this->base_version,
                'revision' => $this->revision,
                'etat' => $this->status,
                'origine' => $this->source_origin,
                'exception_fondateur' => $this->founder_exception,
            ]);
        if ($acteur !== null) {
            $journal->causedBy($acteur);
        }
        $journal->log('Publication initiale du site');
    }
}
