<?php

namespace App\Actions\Editorial;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use App\Support\Enseignement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Ce que la page « S’orienter » propose, à partir des seules formations publiées. */
final readonly class Orienter
{
    /** Les domaines montrés tant que les fiches ne disent pas lesquels mettre en avant. */
    private const EN_AVANT = ['informatique', 'gestion', 'btp', 'comptabilite-finance'];

    public function __construct(private Couverture $couverture) {}

    /** @return array<string,mixed> */
    public function handle(): array
    {
        $niveaux = $this->couverture->niveaux();
        $offres = $this->offres();

        return [
            'niveaux' => $niveaux,
            'rythmes' => $offres['rythmes'],
            'groupes' => $this->groupes($offres),
            'activites' => $activites = $this->activites($offres),
            'directs' => $this->directs($activites),
            'situations' => $this->situations($niveaux, $offres['rythmes']),
            'domaines' => $this->enAvant($offres),
        ];
    }

    /**
     * Un seul passage dans les formations actives. PostgreSQL compte un site une seule fois
     * dans chaque groupe, même si plusieurs de ses domaines ou formations en font partie.
     *
     * @return array{groupes:array<string,object>,domaines:array<string,object>,rythmes:array<string,int>}
     */
    public function offres(): array
    {
        $clauses = [];
        $valeurs = [];
        foreach (config('orientation.groupes') as $code => [, $domaines]) {
            foreach ($domaines as $slug) {
                $clauses[] = 'when ? then ?';
                array_push($valeurs, $slug, (string) $code);
            }
        }
        $programmes = CampusProgram::query()->actifs()
            ->whereIn('campus_id', Campus::query()->publiques()->select('id'))
            ->select(['campus_id', 'domain', 'domain_name', 'schedules'])
            ->selectRaw('case domain '.implode(' ', $clauses).' end as famille', $valeurs);
        $lignes = DB::query()->fromSub($programmes, 'programmes')
            ->selectRaw(<<<'SQL'
                famille, domain, grouping(famille, domain) as rang,
                count(distinct campus_id) as sites, count(*) as formations,
                min(domain_name) as nom,
                count(distinct campus_id) filter (where schedules @> '["soir"]') as soir,
                count(distinct campus_id) filter (where schedules @> '["weekend"]') as weekend
                SQL)
            ->groupByRaw('grouping sets ((famille), (domain), ())')->get();

        $groupes = $domaines = $rythmes = [];
        foreach ($lignes as $ligne) {
            if ($ligne->rang === 1 && $ligne->famille !== null) {
                $groupes[$ligne->famille] = $ligne;
            } elseif ($ligne->rang === 2 && $ligne->domain !== null) {
                $domaines[$ligne->domain] = $ligne;
            } elseif ($ligne->rang === 3) {
                $rythmes = ['soir' => (int) $ligne->soir, 'weekend' => (int) $ligne->weekend];
            }
        }

        return compact('groupes', 'domaines', 'rythmes');
    }

    /** Le nom porté par les formations publiées, sinon celui du catalogue. */
    public static function libelle(string $domaine, ?object $offre = null): string
    {
        return $offre->nom ?? config('orientation.domaines.'.$domaine, 'Autres domaines');
    }

    /**
     * Les dix groupes, leurs domaines et, quand il y en a, la liste qui les réunit.
     *
     * @param  array{groupes:array<string,object>,domaines:array<string,object>,rythmes:array<string,int>}  $offres
     * @return list<array<string,mixed>>
     */
    public function groupes(array $offres): array
    {
        $groupes = [];
        foreach (config('orientation.groupes') as $code => [$titre, $slugs, $dessin]) {
            $domaines = [];
            foreach ($slugs as $slug) {
                $domaines[$slug] = $this->domaine($slug, $offres['domaines'][$slug] ?? null);
            }
            $presents = array_keys(array_filter($domaines, fn (array $domaine) => $domaine['sites'] > 0));
            $offre = $offres['groupes'][$code] ?? null;
            $groupes[] = compact('code', 'titre', 'dessin', 'domaines') + [
                'sites' => (int) ($offre->sites ?? 0),
                'lien' => $presents ? AdressesPubliques::annuaire(['domaine' => implode(',', $presents)]) : null,
                'compte' => $offre ? self::compte($offre) : null,
            ];
        }

        return $groupes;
    }

    /**
     * Les quatre domaines de la page d’entrée : les plus présents dans les fiches, complétés au besoin.
     *
     * @param  array{groupes:array<string,object>,domaines:array<string,object>,rythmes:array<string,int>}  $offres
     * @return array<string,array{titre:string,sites:int}>
     */
    public function enAvant(array $offres, ?string $sauf = null): array
    {
        $connus = array_intersect_key($offres['domaines'], config('orientation.domaines'));
        uasort($connus, fn (object $a, object $b) => $b->sites <=> $a->sites);
        $slugs = array_values(array_diff(array_unique([...array_keys($connus), ...self::EN_AVANT]), [$sauf]));
        $domaines = [];
        foreach (array_slice($slugs, 0, 4) as $slug) {
            $domaines[$slug] = $this->domaine($slug, $offres['domaines'][$slug] ?? null);
        }

        return $domaines;
    }

    /** @return list<array{envie:string,titre:string,lien:string}> les idées courtes que l’accueil tire au sort */
    public static function idees(): array
    {
        $idees = [];
        foreach (config('orientation.idees') as $slug => $envie) {
            $idees[] = ['envie' => $envie, 'titre' => self::libelle($slug), 'lien' => route('orienter.domaine', $slug, false).'/'];
        }

        return $idees;
    }

    /**
     * Les idées courtes qu’aucune des activités ne couvre, en accès direct.
     *
     * @param  list<array<string,mixed>>  $activites
     * @return array<string,string> le titre de chaque domaine
     */
    private function directs(array $activites): array
    {
        $couverts = array_merge(...array_map(fn (array $activite) => array_keys($activite['pistes']), $activites));
        $slugs = array_diff(array_keys(config('orientation.idees')), $couverts);

        return array_combine($slugs, array_map(fn (string $slug) => self::libelle($slug), $slugs));
    }

    /** @return array{titre:string,sites:int} */
    private function domaine(string $slug, ?object $offre): array
    {
        return ['titre' => self::libelle($slug, $offre), 'sites' => (int) ($offre->sites ?? 0)];
    }

    /**
     * @param  array{groupes:array<string,object>,domaines:array<string,object>,rythmes:array<string,int>}  $offres
     * @return list<array<string,mixed>>
     */
    private function activites(array $offres): array
    {
        $activites = [];
        foreach (config('orientation.activites') as $activite) {
            $pistes = [];
            foreach ($activite['pistes'] as $slug) {
                $offre = $offres['domaines'][$slug] ?? null;
                $pistes[$slug] = $this->domaine($slug, $offre) + ['compte' => $offre ? self::compte($offre) : null];
            }
            $activites[] = [...$activite, 'pistes' => $pistes, 'aime' => Str::lcfirst($activite['texte'])];
        }

        return $activites;
    }

    /**
     * Les étapes de la scolarité. Une étape sans école publiée ne s’affiche pas.
     *
     * @param  array<string,int>  $niveaux
     * @param  array<string,int>  $rythmes
     * @return list<array{titre:string,detail:string,icone:string,choix:list<array{libelle:?string,sites:int,lien:string}>}>
     */
    private function situations(array $niveaux, array $rythmes): array
    {
        $situations = [];
        foreach ([
            ['Première rentrée', 'Crèche, maternelle ou primaire', 'batiment', 'M,P'],
            ['Après le CM2', 'Les collèges', 'livre', 'C'],
            ['En 3e ou après le BEPC', 'Les lycées', 'ecole', 'L'],
            ['Voie technique et professionnelle', 'Lycées et centres techniques', 'filtre', 'T'],
            ['Au lycée ou après le bac', 'Supérieur et autres formations', 'ecole', 'S'],
        ] as [$titre, $detail, $icone, $niveau]) {
            if ($niveaux[$niveau]) {
                $situations[] = compact('titre', 'detail', 'icone')
                    + ['choix' => [['libelle' => null, 'sites' => $niveaux[$niveau], 'lien' => AdressesPubliques::annuaire(['niveau' => $niveau])]]];
            }
        }
        $choix = [];
        foreach (['soir', 'weekend'] as $rythme) {
            if ($rythmes[$rythme]) {
                $choix[] = ['libelle' => Enseignement::RYTHMES[$rythme], 'sites' => $rythmes[$rythme], 'lien' => AdressesPubliques::annuaire(['rythme' => $rythme])];
            }
        }
        if ($choix) {
            $situations[] = ['titre' => 'Je travaille et je veux me former', 'detail' => 'Des cours hors de la journée', 'icone' => 'soir', 'choix' => $choix];
        }

        return $situations;
    }

    private static function compte(object $offre): string
    {
        return Enseignement::nombre((int) $offre->formations, 'formation', 'formations')
            .' · '.Enseignement::nombre((int) $offre->sites, 'site', 'sites');
    }
}
