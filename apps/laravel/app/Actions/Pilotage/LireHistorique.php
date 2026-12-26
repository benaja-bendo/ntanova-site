<?php

namespace App\Actions\Pilotage;

use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Recherche\TrouverEcole;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Requete;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ce qui a changé sur les pages, toutes sortes de demandes confondues, du plus récent au plus ancien.
 *
 * @phpstan-type Filtres array{site: string, ecole: string, personne: string, circuit: string, statut: string, urgent: bool, origine: string, depuis: string, jusqua: string}
 */
final readonly class LireHistorique
{
    public const PAR_PAGE = 25;

    private const SOURCES = [
        'rubriques' => CampusSectionProposal::class, 'formations' => ProgramProposal::class, 'horaires' => PageProposal::class,
        'accords' => PublicationAgreement::class, 'premiere' => CampusPublicationProposal::class,
    ];

    /** Un même mot à l'écran, écrit autrement selon la demande. */
    private const STATUTS = [
        '' => ['a_verifier' => ['diffusee', 'echec']],
        'accords' => ['a_verifier' => ['diffuse', 'echec'], 'diffusee' => ['diffuse'], 'constatee' => ['constate'], 'envoyee' => ['soumis'],
            'acceptee' => ['verifie'], 'confirmee' => ['verifie'], 'refusee' => ['refuse'], 'retiree' => ['retire'], 'remplacee' => ['remplace']],
        'premiere' => ['a_verifier' => ['publiee', 'echec'], 'diffusee' => ['publiee'], 'envoyee' => ['preparee'], 'preparee' => []],
    ];

    private const PERSONNES = [
        'rubriques' => ['author_id', 'confirmed_by', 'decided_by', 'published_by'], 'formations' => ['author_id', 'confirmed_by', 'decided_by', 'published_by'],
        'horaires' => ['author_id', 'decided_by'], 'accords' => ['author_id', 'verified_by', 'published_by', 'closed_by'],
        'premiere' => ['author_id', 'confirmed_by', 'decided_by', 'published_by'], 'decisions' => ['actor_id'],
    ];

    public function __construct(private RaconterChangement $raconter) {}

    /** L'état demandé par un lien, avec le mot que la liste des états emploie. */
    public static function statut(string $statut): string
    {
        return (string) (array_search([$statut], array_diff_key(self::STATUTS['accords'], ['confirmee' => 1]), true) ?: $statut);
    }

    /**
     * @param  Filtres  $filtres
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function handle(array $filtres, User $lecteur): LengthAwarePaginator
    {
        $sources = array_filter([...array_keys(self::SOURCES), 'decisions'], fn (string $source): bool => match ($source) {
            'rubriques' => in_array($filtres['circuit'], ['', $source], true),
            'horaires' => ! $filtres['urgent'] && in_array($filtres['circuit'], ['', $source], true) && $filtres['origine'] !== 'ntanova',
            'premiere' => ! $filtres['urgent'] && in_array($filtres['circuit'], ['', $source], true) && $filtres['origine'] !== 'ecole',
            // Un ancien prix, un ancien numéro ou la page entière : la décision seule en garde la trace.
            'decisions' => ! $filtres['urgent'] && in_array($filtres['circuit'], ['', 'accords', 'premiere'], true) && in_array($filtres['statut'], ['', 'ancienne_retiree'], true),
            default => ! $filtres['urgent'] && in_array($filtres['circuit'], ['', $source], true),
        });
        $parAdresse = $filtres['personne'] !== '' && $lecteur->peutEnInterne('acces');
        $toutes = null;
        foreach ($sources as $source) {
            $une = $this->source($source, $filtres, $parAdresse);
            $toutes = $toutes === null ? $une : $toutes->unionAll($une);
        }
        $page = $toutes === null ? new LengthAwarePaginator([], 0, self::PAR_PAGE)
            : DB::query()->fromSub($toutes, 'historique')->orderByDesc('quand')->orderByDesc('id')->paginate(self::PAR_PAGE);

        return $page->setCollection(collect($this->lignes($page->getCollection()->all(), $lecteur)));
    }

    /**
     * @param  list<object>  $trouvees
     * @return list<array<string, mixed>>
     */
    private function lignes(array $trouvees, User $lecteur): array
    {
        $ids = collect($trouvees)->groupBy('source')->map(fn ($groupe) => $groupe->pluck('id')->all());
        $changements = [];
        foreach (self::SOURCES as $source => $modele) {
            if ($ids->has($source)) {
                foreach ($modele::query()->with($source === 'formations' ? ['campus.institution', 'formation'] : ['campus.institution'])->findMany($ids[$source]) as $item) {
                    $changements[$source.'.'.$item->id] = $item;
                }
            }
        }
        foreach ($ids->has('decisions') ? RaconterChangement::decisions($ids['decisions']) : [] as $id => $une) {
            $changements['decisions.'.$id] = $une;
        }
        $changements = array_replace(array_intersect_key(array_flip(array_map(fn (object $une): string => $une->source.'.'.$une->id, $trouvees)), $changements), $changements);
        $sites = Campus::query()->with('institution')->findMany(array_column(array_filter($changements, is_array(...)), 'site'))->keyBy('id');
        $racontees = $this->raconter->handle($changements, $lecteur);

        return collect($changements)->map(fn (object|array $un, string $cle): array => $racontees[$cle] + [
            'demande' => is_array($un) ? null : $un, 'site' => is_array($un) ? $sites->get($un['site']) : $un->campus,
        ])->values()->all();
    }

    /** @param Filtres $filtres */
    private function source(string $source, array $filtres, bool $parAdresse): Requete
    {
        $table = $source === 'decisions' ? 'publication_decisions' : (new (self::SOURCES[$source]))->getTable();
        // La date affichée est celle du dernier geste : c'est elle que l'on trie et que l'on filtre.
        $quand = $source === 'decisions' ? 'created_at' : 'updated_at';
        $q = DB::table($table)->selectRaw("'{$source}'::text as source, id::text as id, {$quand} as quand");
        $filtres['site'] !== '' ? $q->where('campus_id', $filtres['site']) : $q->whereIn('campus_id', Campus::query()->whereHas('institution')->where('private_status', 'ouvert')
            // Une page retirée ne sort de la liste que pour ses anciennes demandes : son retrait, lui, se lit.
            ->when($source !== 'decisions' && $filtres['ecole'] === '', fn (Builder $sites) => $sites->where('publication', '!=', 'retiree'))->select('id')->toBase());
        if ($filtres['ecole'] !== '') {
            $q->whereIn('campus_id', Campus::query()->tap(fn (Builder $sites) => TrouverEcole::filtrer($sites, $filtres['ecole']))->select('id')->toBase());
        }
        if ($filtres['personne'] !== '') {
            $personnes = $this->personnes($filtres['personne'], $parAdresse);
            $q->where(function (Requete $choix) use ($source, $personnes): void {
                foreach (self::PERSONNES[$source] as $colonne) {
                    $choix->orWhereIn($colonne, clone $personnes);
                }
            });
        }
        if ($filtres['depuis'] !== '') {
            $q->where($quand, '>=', Carbon::parse($filtres['depuis'], 'Africa/Brazzaville')->startOfDay()->utc());
        }
        if ($filtres['jusqua'] !== '') {
            $q->where($quand, '<', Carbon::parse($filtres['jusqua'], 'Africa/Brazzaville')->addDay()->startOfDay()->utc());
        }
        if ($filtres['urgent']) {
            $q->where('urgent', true);
        }
        if ($source === 'decisions') {
            return $q->whereIn('action', [...($filtres['circuit'] === 'premiere' ? [] : RetirerAncienneValeur::gestes($filtres['origine'])),
                ...($filtres['circuit'] === 'accords' || $filtres['origine'] === 'ecole' ? [] : RaconterChangement::PAGE)]);
        }
        $this->etat($q, $source, $filtres['statut']);
        match (true) {
            $filtres['origine'] === '' || in_array($source, ['horaires', 'premiere'], true) => null,
            $source === 'accords' => $q->where('source', $filtres['origine'] === 'ntanova' ? PublicationAgreement::NOTE : 'espace_ecole'),
            // Une correction que l'école a confirmée garde son accès : NTanova l'a pourtant préparée.
            $filtres['origine'] === 'ecole' => $q->whereNotNull('membership_id')->whereNull('confirmation_due_at'),
            default => $q->where(fn (Requete $choix) => $choix->whereNull('membership_id')->orWhereNotNull('confirmation_due_at')),
        };

        return $q;
    }

    private function etat(Requete $q, string $source, string $statut): void
    {
        if ($statut === '') {
            return;
        }
        $aConfirmer = PublicationAgreement::query()->aConfirmer()->select('id')->toBase();
        if ($source === 'accords' && $statut === 'a_confirmer') {
            $q->whereIn('id', $aConfirmer);

            return;
        }
        $q->whereIn('status', self::STATUTS[$source][$statut] ?? self::STATUTS[''][$statut] ?? [$statut]);
        if ($source === 'accords' && $statut === 'acceptee') {
            $q->whereNull('confirmed_at')->whereNotIn('id', $aConfirmer);
        }
        if ($source === 'accords' && $statut === 'confirmee') {
            $q->whereNotNull('confirmed_at');
        }
    }

    /** Chaque mot dans le nom ; dans l'adresse aussi, pour qui gère les accès et la voit déjà. */
    private function personnes(string $texte, bool $parAdresse): Requete
    {
        $personnes = User::query()->select('id');
        foreach (preg_split('/\s+/u', $texte, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            $terme = TexteRecherche::normaliser($mot);
            $personnes->where(fn (Builder $choix) => $choix->when($parAdresse, fn (Builder $adresses) => $adresses->whereRaw('strpos(lower(email), ?) > 0', [Str::lower($mot)]),
                // Un mot sans lettre ni chiffre n'est dans aucun nom.
                fn (Builder $aucune) => $aucune->whereRaw('false'))
                ->when($terme !== '', fn (Builder $noms) => $noms->orWhereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$terme])));
        }

        return $personnes->toBase();
    }
}
