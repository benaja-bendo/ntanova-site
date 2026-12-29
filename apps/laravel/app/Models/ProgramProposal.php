<?php

namespace App\Models;

use App\Models\Concerns\ConfirmeParEcole;
use Database\Factories\ProgramProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property array<string,mixed>|null $payload
 * @property array<string,mixed>|null $evidence
 * @property list<array{geste:string,texte:string,le?:string}>|null $dialogue
 * @property bool $founder_exception
 * @property bool $direct_publication
 * @property Carbon|null $follow_up_on
 * @property Carbon|null $proposed_at
 * @property Carbon|null $decided_at
 * @property Carbon|null $published_at
 */
#[Hidden(['payload', 'evidence', 'dialogue', 'author_id', 'confirmed_by', 'membership_id', 'request_id'])]
class ProgramProposal extends Model
{
    /** @use HasFactory<ProgramProposalFactory> */
    use ConfirmeParEcole, HasFactory, HasUuids;

    public const OPERATIONS = [
        'creer' => 'Ajouter une formation', 'corriger' => 'Corriger la formation', 'retirer' => 'Retirer la formation',
        'ajouter_groupe' => 'Ajouter un groupe', 'modifier_groupe' => 'Modifier le groupe', 'retirer_groupe' => 'Retirer le groupe',
    ];

    public const MANQUES = [
        'offre' => 'Formation proposée sur ce site', 'duree' => 'Durée de la formation', 'horaires' => 'Jours et heures de cours',
        'rentree' => 'Dates du groupe', 'complet' => 'Groupe complet ou à confirmer', 'conditions' => 'Conditions d’admission',
    ];

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['diffusee', 'echec', 'constatee'];

    public const EN_PREPARATION = ['preparee', 'contactee', 'recue'];

    public const EN_COURS = ['envoyee', 'precision', 'acceptee', 'a_confirmer', 'confirmee'];

    public const A_VERIFIER = ['diffusee', 'echec'];

    protected $attributes = ['revision' => 1, 'founder_exception' => false, 'direct_publication' => false];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array', 'evidence' => 'encrypted:array', 'dialogue' => 'encrypted:array',
            'founder_exception' => 'boolean', 'direct_publication' => 'boolean', 'follow_up_on' => 'date', 'proposed_at' => 'datetime', 'decided_at' => 'datetime', 'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<CampusProgram,$this> */
    public function formation(): BelongsTo
    {
        return $this->belongsTo(CampusProgram::class, 'program_id');
    }

    /** @param Builder<ProgramProposal> $query */
    #[Scope]
    protected function aSuivre(Builder $query): void
    {
        $query->whereIn('status', [...self::EN_PREPARATION, ...self::EN_COURS, ...self::A_VERIFIER]);
    }

    /** Ce que ferme le retrait de la page. @param Builder<static> $query */
    #[Scope]
    protected function fermeesAuRetrait(Builder $query): void
    {
        $query->whereIn('status', [...self::EN_PREPARATION, ...self::EN_COURS, ...self::A_VERIFIER, 'constatee']);
    }

    public static function retirerSite(Campus $site): void
    {
        self::query()->where('campus_id', $site->id)->fermeesAuRetrait()
            ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
    }

    public function participe(User $acteur): bool
    {
        return in_array($acteur->id, [$this->author_id, $this->confirmed_by], true);
    }

    public function tracer(?User $acteur, string $geste, ?string $mandat = null): void
    {
        $trace = activity('formations')->performedOn($this)->event($geste);
        $acteur ? $trace->causedBy($acteur) : $trace->causedByAnonymous();
        $trace->withProperties(['site' => $this->campus_id, 'operation' => $this->operation, 'version' => $this->base_version,
            'revision' => $this->revision, 'etat' => $this->status, 'mandat' => $mandat ?? $this->membership_id])
            ->log('Suivi de la formation');
    }
}
