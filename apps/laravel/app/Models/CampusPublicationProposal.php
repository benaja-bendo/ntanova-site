<?php

namespace App\Models;

use App\Actions\Pages\PublierBrouillon;
use App\Enums\Publication;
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
 * @property array<string,mixed> $snapshot
 * @property list<array{id: string, revision: int, kept: bool}>|null $seen_sections
 * @property list<array{geste:string,texte:string}>|null $dialogue
 * @property bool $founder_exception
 * @property string|null $confirmed_by
 * @property string|null $membership_id
 * @property int|null $membership_revision
 * @property int|null $function_revision
 * @property Carbon|null $confirmation_due_at
 * @property Carbon|null $source_date
 * @property Carbon|null $decided_at
 * @property Carbon|null $published_at
 */
#[Hidden(['source_reference', 'reason', 'snapshot', 'author_id', 'dialogue', 'confirmed_by', 'membership_id'])]
class CampusPublicationProposal extends Model
{
    use ConfirmeParEcole, HasUuids {
        etat as private etatAffichage;
    }

    /** Ce que lit NTanova après l'envoi d'une page entière. */
    public const PAGE_ENVOYEE = 'C’est envoyé à l’école. Rien n’est en ligne tant qu’elle n’a pas confirmé.';

    /** Ce que lit l'école après sa réponse sur une page entière. */
    public const PAGE_REPONSES = [
        'confirmer' => 'Merci, c’est confirmé. NTanova va mettre votre page en ligne. Vous verrez ici quand ce sera fait.',
        'refuser' => 'Merci. Rien ne paraît. NTanova a reçu votre raison.',
        'annuler' => 'Votre accord est retiré. Rien ne paraît.',
    ];

    public const ORIGINES = [
        'relais' => 'Relevé ou correction de relais',
        'fondateur' => 'Recherche documentée du fondateur',
        'declaration_ecole' => 'Déclaration d’une école',
        'signalement' => 'Signalement vérifié d’un visiteur',
        'institutionnel' => 'Référence institutionnelle documentée',
    ];

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['publiee', 'echec', 'constatee'];

    public const OUVERTES = ['preparee', 'acceptee', 'a_confirmer', 'confirmee'];

    /** Chez l'école, ou revenue avec son oui. */
    public const ENVOYEES = ['a_confirmer', 'confirmee'];

    public const A_VERIFIER = ['publiee', 'echec'];

    protected $attributes = ['revision' => 1, 'founder_exception' => false];

    /** Préparée veut dire ici : la page entière attend sa relecture. */
    public function etat(bool $ecole = false): string
    {
        return $this->status === 'preparee' ? MotsDEtat::mot('page_preparee', $ecole) : $this->etatAffichage($ecole);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'founder_exception' => 'boolean',
            'source_reference' => 'encrypted',
            'source_date' => 'date',
            'reason' => 'encrypted',
            'snapshot' => 'encrypted:array',
            'dialogue' => 'encrypted:array',
            'seen_sections' => 'array',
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

    /**
     * Envoyées à l'école, puis la page a changé : elle n'a pas lu ce qui paraîtrait. Une rubrique retenue a bougé, une autre
     * est arrivée, ou le nom de l'établissement a changé.
     *
     * @param  Builder<CampusPublicationProposal>  $query
     */
    #[Scope]
    protected function depassees(Builder $query): void
    {
        $query->whereIn('status', self::ENVOYEES)->whereRaw(self::changee());
    }

    /** La même condition, sans regarder l'état : elle sert aussi juste avant l'envoi. */
    public static function changee(): string
    {
        $rubriques = "'".implode("','", PublierBrouillon::RUBRIQUES_ADMISSIBLES)."'";

        return <<<SQL
            (exists (select 1 from campuses c join institutions i on i.id = c.institution_id where c.id = campus_publication_proposals.campus_id
                and (c.page_version <> campus_publication_proposals.base_version or i.updated_at > campus_publication_proposals.created_at))
            or exists (select 1 from jsonb_to_recordset(campus_publication_proposals.seen_sections) as vue(id uuid, revision int, kept boolean)
                where vue.kept and not exists (select 1 from campus_section_proposals r where r.id = vue.id and r.revision = vue.revision and r.status in ('envoyee', 'acceptee')))
            or exists (select 1 from campus_section_proposals r where r.campus_id = campus_publication_proposals.campus_id and r.membership_id is null
                and r.status in ('envoyee', 'acceptee') and r.operation = 'enregistrer' and r.section in ({$rubriques})
                and not exists (select 1 from jsonb_to_recordset(campus_publication_proposals.seen_sections) as vue(id uuid) where vue.id = r.id)))
            SQL;
    }

    /**
     * Rien ne l'a remplacée : ni une version plus récente de la même page, ni sa mise en ligne.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function derniereVersion(Builder $query): void
    {
        $query->whereRaw('not exists (select 1 from campus_publication_proposals suivante where suivante.campus_id = campus_publication_proposals.campus_id
                and (suivante.created_at, suivante.id) > (campus_publication_proposals.created_at, campus_publication_proposals.id))')
            ->whereHas('campus', fn (Builder $lieu) => $lieu->where('publication', '<>', Publication::Publiee->value));
    }

    /** Cette rubrique est-elle dans une page que l'école lit ou a confirmée, et qui n'a pas changé depuis ? */
    public static function contient(string $colonne, string ...$etats): string
    {
        $etats = "'".implode("','", $etats ?: self::ENVOYEES)."'";

        return "exists (select 1 from campus_publication_proposals where status in ({$etats}) and not ".self::changee()
            ." and exists (select 1 from jsonb_to_recordset(seen_sections) as retenue(id uuid, kept boolean) where retenue.kept and retenue.id = {$colonne}))";
    }

    /** La page est retirée : la demande se ferme, l'école n'a plus rien à confirmer. */
    public static function retirerSite(Campus $site): void
    {
        self::query()->where('campus_id', $site->id)->ouvertes()->update(['status' => 'retiree', 'revision' => DB::raw('revision + 1')]);
    }

    /** Qui a écrit cette page : la personne qui l'a préparée, et celles qui ont écrit une rubrique retenue. */
    public function participe(User $acteur): bool
    {
        return $this->author_id === $acteur->id || $this->aEcritUneRubrique($acteur);
    }

    public function aEcritUneRubrique(User $acteur): bool
    {
        $retenues = $this->snapshot['propositions'] ?? [];
        // Préparée avant que l'auteur de chaque rubrique soit gardé : il se relit.
        $auteurs = array_all($retenues, fn (array $r): bool => isset($r['auteur']))
            ? array_column($retenues, 'auteur')
            : CampusSectionProposal::query()->whereKey(array_column($retenues, 'id'))->pluck('author_id')->all();

        return in_array($acteur->id, $auteurs, true);
    }

    public function tracer(?User $acteur, string $geste, ?string $mandat = null): void
    {
        $journal = activity('page')->performedOn($this)->event($geste)
            ->withProperties([
                'site' => $this->campus_id,
                'version' => $this->base_version,
                'revision' => $this->revision,
                'etat' => $this->status,
                'origine' => $this->source_origin,
                'exception_fondateur' => $this->founder_exception,
            ] + ($mandat === null ? [] : ['mandat' => $mandat]));
        if ($acteur !== null) {
            $journal->causedBy($acteur);
        }
        $journal->log('Publication initiale du site');
    }
}
