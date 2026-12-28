<?php

namespace App\Actions\Editorial;

use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\TexteRecherche;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Où suivre les formations d’un domaine. Les nombres sont ceux de la liste qu’ouvre chaque lien. */
final readonly class ExplorerDomaine
{
    public function __construct(private ChercherSites $recherche, private Orienter $orienter) {}

    /**
     * @param  ?string  $ville  la ville demandée, retenue seulement si elle porte des fiches publiées
     * @return array<string,mixed>
     */
    public function handle(string $domaine, ?string $ville = null): array
    {
        [$total, $villes] = $this->villes($domaine);
        $publiees = $this->villesPubliees();
        $demandee = $ville === null ? null : ($publiees[TexteRecherche::normaliser($ville)] ?? null);
        $exemples = $total ? $this->exemples($domaine) : [];
        $titre = Orienter::libelle($domaine, $exemples[0] ?? null);
        $activite = collect(config('orientation.activites'))->first(fn (array $activite) => in_array($domaine, $activite['pistes'], true));
        $voisins = [];
        foreach ($activite['pistes'] ?? [] as $slug) {
            if ($slug !== $domaine) {
                $voisins[$slug] = Orienter::libelle($slug);
            }
        }

        return [
            'domaine' => $domaine,
            'titre' => $titre,
            // Au milieu d’une phrase : « en gestion », mais « en BTP ».
            'dans' => preg_match('/^\p{Lu}{2}/u', $titre) ? $titre : Str::lcfirst($titre),
            'dessin' => $this->dessin($domaine),
            'total' => $total,
            'lien' => AdressesPubliques::annuaire(['domaine' => $domaine]),
            'villes' => $villes,
            'ailleurs' => array_values(array_diff_key($publiees, $villes)),
            'demandee' => $demandee,
            'demandeeAvecOffres' => $demandee === null ? null : ($villes[TexteRecherche::normaliser($demandee)]['lien'] ?? null),
            'exemples' => array_map(fn (object $formation) => $formation->title, $exemples),
            'activite' => $activite ? Str::lcfirst($activite['texte']) : null,
            'conseil' => $activite['conseil'] ?? null,
            'voisins' => $voisins,
            // D’autres pistes seulement quand ce domaine n’a aucune offre : sinon, on élargit sans le perdre.
            'autres' => ! $total ? array_filter($this->orienter->enAvant($this->orienter->offres(), $domaine), fn (array $autre) => $autre['sites'] > 0) : [],
        ];
    }

    public function dessin(string $domaine): string
    {
        $groupe = collect(config('orientation.groupes'))->first(fn (array $groupe) => in_array($domaine, $groupe[1], true));

        return config('orientation.dessins.'.$domaine, $groupe[2] ?? 'matieres');
    }

    /** @return array{int,array<string,array{nom:string,sites:int,lien:string}>} le total des sites, puis les villes par clé de comparaison */
    private function villes(string $domaine): array
    {
        $sites = $this->recherche->requete(new Criteres(['domaine' => $domaine]))->reorder()->toBase();
        $cle = TexteRecherche::sql('city');
        $lignes = DB::query()->fromSub($sites, 'site')
            ->selectRaw("grouping({$cle}) as total, {$cle} as cle, min(city) as nom, count(*) as sites")
            ->groupByRaw("grouping sets (({$cle}), ())")->orderByDesc('sites')->orderBy('nom')->get();
        $total = 0;
        $villes = [];
        foreach ($lignes as $ligne) {
            if ($ligne->total) {
                $total = (int) $ligne->sites;
            } elseif (filled($ligne->nom)) {
                $villes[$ligne->cle] = ['nom' => $ligne->nom, 'sites' => (int) $ligne->sites,
                    'lien' => AdressesPubliques::annuaire(['domaine' => $domaine, 'ville' => $ligne->nom])];
            }
        }

        return [$total, $villes];
    }

    /** @return array<string,string> les villes qui portent au moins une fiche publiée, par clé de comparaison */
    private function villesPubliees(): array
    {
        $noms = Campus::query()->publiques()->whereNotNull('city')->select('city')->distinct()->orderBy('city')->pluck('city');

        return $noms->filter()->mapWithKeys(fn (string $nom) => [TexteRecherche::normaliser($nom) => $nom])->all();
    }

    /**
     * Quelques intitulés publiés, un par diplôme, pour dire ce que recouvre le domaine.
     *
     * @return list<object{title:string,nom:?string}>
     */
    private function exemples(string $domaine): array
    {
        return CampusProgram::query()->actifs()->whereIn('campus_id', Campus::query()->publiques()->select('id'))
            ->where('domain', $domaine)
            ->selectRaw("distinct on (coalesce(diploma, '')) title, domain_name as nom")
            ->orderByRaw("coalesce(diploma, ''), title")->limit(5)->toBase()->get()->all();
    }
}
