<?php

namespace App\Models;

use App\Models\Concerns\ConfirmeParEcole;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property array<string,mixed> $payload
 * @property array<string,mixed>|null $evidence
 * @property list<array{geste:string,texte:string}>|null $dialogue
 * @property bool $urgent
 * @property bool $founder_exception
 * @property string|null $urgent_reason
 * @property Carbon|null $decided_at
 * @property Carbon|null $published_at
 */
#[Hidden(['payload', 'evidence', 'dialogue', 'urgent_reason', 'author_id', 'confirmed_by', 'membership_id'])]
class CampusSectionProposal extends Model
{
    use ConfirmeParEcole, HasUuids;

    public const RUBRIQUES = [
        'identite' => 'Identité et liens',
        'localisation' => 'Localisation et repère',
        'enseignement' => 'Cycles, langues et horaires',
        'equipements' => 'Équipements sur place',
        'places_effectifs' => 'Places et effectifs',
        'mot_direction' => 'Mot de la direction',
        'photos' => 'Photos et logo',
        'admissions' => 'Admissions',
        'agrements' => 'Références administratives',
        'actualites' => 'Actualités',
    ];

    public const SLUGS = [
        'identite' => 'identite-et-liens',
        'localisation' => 'localisation-et-repere',
        'enseignement' => 'cycles-langues-horaires',
        'equipements' => 'equipements',
        'places_effectifs' => 'places-et-effectifs',
        'mot_direction' => 'mot-de-la-direction',
        'photos' => 'photos-et-logo',
        'admissions' => 'admissions',
        'agrements' => 'references-administratives',
        'actualites' => 'actualites',
    ];

    public const TOUTES_RUBRIQUES = self::RUBRIQUES + [
        'telephone' => 'Téléphone public',
    ];

    public const OPERATIONS = [
        'enregistrer' => 'Ajouter ou mettre à jour',
        'retirer' => 'Retirer de la page publique',
    ];

    public const ETATS = [
        'envoyee' => 'En cours de vérification',
        'precision' => 'Précision demandée',
        'acceptee' => 'Acceptée, en attente de mise en ligne',
        'a_confirmer' => 'À confirmer par l’école',
        'confirmee' => 'Confirmée par l’école, à publier',
        'sans_reponse' => 'Sans réponse de l’école après 30 jours',
        'refusee' => 'Refusée',
        'retiree' => 'Demande retirée',
        'diffusee' => 'Pas encore visible',
        'echec' => 'Toujours pas visible',
        'constatee' => 'En ligne',
        'remplacee' => 'Version remplacée ou retirée',
    ];

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['diffusee', 'echec', 'constatee'];

    public const A_VERIFIER = ['diffusee', 'echec'];

    public static function slugPour(string $rubrique): string
    {
        return self::SLUGS[$rubrique] ?? $rubrique;
    }

    public static function depuisSlug(string $slug): ?string
    {
        if (array_key_exists($slug, self::RUBRIQUES)) {
            return $slug;
        }

        $cle = array_search($slug, self::SLUGS, true);

        return is_string($cle) ? $cle : null;
    }

    public static function patternSlugs(): string
    {
        return implode('|', array_values(array_unique([...array_keys(self::RUBRIQUES), ...array_values(self::SLUGS)])));
    }

    public const EN_COURS = ['envoyee', 'precision', 'acceptee', 'a_confirmer', 'confirmee'];

    protected $attributes = ['revision' => 1, 'urgent' => false, 'founder_exception' => false];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'evidence' => 'encrypted:array',
            'dialogue' => 'encrypted:array',
            'urgent' => 'boolean',
            'founder_exception' => 'boolean',
            'urgent_reason' => 'encrypted',
            'decided_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @param Builder<CampusSectionProposal> $query */
    #[Scope]
    protected function aSuivre(Builder $query): void
    {
        $query->whereIn('status', self::EN_COURS);
    }

    public static function retirerSite(Campus $site): void
    {
        self::query()->where('campus_id', $site->id)
            ->whereIn('status', [...self::EN_COURS, ...self::A_VERIFIER, 'constatee'])
            ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
    }

    public function participe(User $acteur): bool
    {
        return in_array($acteur->id, [$this->author_id, $this->confirmed_by], true);
    }

    public function tracer(?User $acteur, string $geste, ?string $mandat = null): void
    {
        $trace = activity('rubriques')->performedOn($this)->event($geste);
        $acteur ? $trace->causedBy($acteur) : $trace->causedByAnonymous();
        $trace->withProperties([
            'site' => $this->campus_id,
            'rubrique' => $this->section,
            'operation' => $this->operation,
            'urgent' => $this->urgent,
            'version' => $this->base_version,
            'revision' => $this->revision,
            'etat' => $this->status,
            'mandat' => $mandat ?? $this->membership_id,
        ])->log('Suivi des rubriques de la page');
    }
}
