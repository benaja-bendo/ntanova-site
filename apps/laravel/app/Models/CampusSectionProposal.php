<?php

namespace App\Models;

use App\Models\Concerns\ConfirmeParEcole;
use App\Support\Demandes\MotsDEtat;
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
 * @property list<array{geste:string,texte:string,le?:string}>|null $dialogue
 * @property bool $urgent
 * @property bool $founder_exception
 * @property bool $direct_publication
 * @property string|null $urgent_reason
 * @property Carbon|null $decided_at
 * @property Carbon|null $published_at
 */
#[Hidden(['payload', 'evidence', 'dialogue', 'urgent_reason', 'author_id', 'confirmed_by', 'membership_id'])]
class CampusSectionProposal extends Model
{
    use ConfirmeParEcole {
        etat as private etatHabituel;
    }
    use HasUuids;

    /** Un retrait urgent de numéro, fermé par le nouveau numéro de l'école. */
    public const NOUVEAU_NUMERO = 'nouveau_numero';

    /** Le début du motif d'un retrait demandé par une personne vérifiée. Il reste quand le message s'efface. */
    public const SUR_DEMANDE = 'Demandé par une personne vérifiée.';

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

    /** @var list<self> Les demandes que celle-ci vient de remplacer, le temps de le dire à qui l'envoie. */
    public array $remplacees = [];

    protected $attributes = ['revision' => 1, 'urgent' => false, 'founder_exception' => false, 'direct_publication' => false];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'evidence' => 'encrypted:array',
            'dialogue' => 'encrypted:array',
            'urgent' => 'boolean',
            'founder_exception' => 'boolean',
            'direct_publication' => 'boolean',
            'urgent_reason' => 'encrypted',
            'decided_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** Combien de photos cette personne a envoyées pour cette page, quelle que soit leur suite : le nombre ne redescend jamais. */
    public static function photosEnvoyees(Campus $site, User $auteur): int
    {
        return self::query()->where('campus_id', $site->id)->where('section', 'photos')->where('operation', 'enregistrer')->where('author_id', $auteur->id)->count();
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function etat(bool $ecole = false): string
    {
        return $this->status === 'remplacee' && array_any($this->dialogue ?? [], fn (array $echange): bool => $echange['geste'] === self::NOUVEAU_NUMERO)
            ? MotsDEtat::mot('remplacee_numero', $ecole) : $this->etatHabituel($ecole);
    }

    /** @param Builder<CampusSectionProposal> $query */
    #[Scope]
    protected function aSuivre(Builder $query): void
    {
        $query->whereIn('status', self::EN_COURS);
    }

    /** Ce que ferme le retrait de la page. @param Builder<static> $query */
    #[Scope]
    protected function fermeesAuRetrait(Builder $query): void
    {
        $query->whereIn('status', [...self::EN_COURS, ...self::A_VERIFIER, 'constatee']);
    }

    public static function retirerSite(Campus $site): void
    {
        self::query()->where('campus_id', $site->id)->fermeesAuRetrait()
            ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
    }

    /** Cette demande ne fait que cacher, et vite : elle n'attend jamais la fin d'un désaccord. */
    public function cacheEnUrgence(): bool
    {
        return $this->urgent && $this->operation === 'retirer';
    }

    /** Ce retrait urgent répond à une personne que NTanova a vérifiée. */
    public function surDemande(): bool
    {
        return $this->urgent && ($this->public_request_id !== null || str_starts_with((string) $this->urgent_reason, self::SUR_DEMANDE));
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
