<?php

namespace App\Actions\Editorial;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class Orienter
{
    public function __construct(private Couverture $couverture) {}

    /** @return array<string,mixed> */
    public function handle(): array
    {
        $niveaux = $this->couverture->niveaux();
        $offres = $this->offres();
        $groupes = [];
        foreach (config('orientation.groupes') as $code => [$titre, $exemples, $domaines]) {
            $presents = array_filter($domaines, fn (string $domaine) => isset($offres['domaines'][$domaine]));
            $groupes[] = [
                ...compact('code', 'titre', 'exemples'),
                ...$this->proposition($offres['groupes'][$code] ?? null, implode(',', $presents)),
            ];
        }
        $activites = [];
        foreach (config('orientation.activites') as $activite) {
            $pistes = [];
            foreach ($activite['pistes'] as $domaine => $nom) {
                $offre = $offres['domaines'][$domaine] ?? null;
                $pistes[$domaine] = [
                    'titre' => $offre->nom ?? $nom,
                    'exemple' => $offre->exemple ?? null,
                    ...$this->proposition($offre, $domaine),
                ];
            }
            $activites[] = [...$activite, 'pistes' => $pistes, 'aime' => Str::lcfirst($activite['texte'])];
        }
        $rythmes = $offres['rythmes'];
        $situations = [];
        foreach ([
            ['Mon enfant entre à l’école', 'Maternelle et primaire', 'M,P'],
            ['Après le CM2', 'Le collège', 'C'],
            ['En 3e ou après le BEPC', 'Le lycée', 'L'],
            ['Au lycée ou après le bac', 'Supérieur et formations', 'S'],
        ] as [$titre, $detail, $niveau]) {
            if ($niveaux[$niveau]) {
                $situations[] = [$titre, $detail, $niveaux[$niveau], AdressesPubliques::annuaire(['niveau' => $niveau])];
            }
        }
        foreach (['soir' => 'Cours du soir', 'weekend' => 'Cours du week-end'] as $rythme => $detail) {
            if ($rythmes[$rythme]) {
                $situations[] = ['Je travaille et je veux me former', $detail, $rythmes[$rythme], AdressesPubliques::annuaire(['rythme' => $rythme])];
                break;
            }
        }

        return compact('situations', 'niveaux', 'rythmes', 'groupes', 'activites');
    }

    /**
     * Un seul passage dans les formations actives. PostgreSQL compte un site une seule fois
     * dans chaque groupe, même si plusieurs de ses domaines ou formations en font partie.
     *
     * @return array{groupes:array<string,object>,domaines:array<string,object>,rythmes:array<string,int>}
     */
    private function offres(): array
    {
        $clauses = [];
        $valeurs = [];
        foreach (config('orientation.groupes') as $code => [, , $domaines]) {
            foreach ($domaines as $slug) {
                $clauses[] = 'when ? then ?';
                array_push($valeurs, $slug, (string) $code);
            }
        }
        $programmes = CampusProgram::query()->actifs()
            ->whereIn('campus_id', Campus::query()->publiques()->select('id'))
            ->select(['campus_id', 'domain', 'domain_name', 'schedules', 'title'])
            ->selectRaw('case domain '.implode(' ', $clauses).' end as famille', $valeurs);
        $lignes = DB::query()->fromSub($programmes, 'programmes')
            ->selectRaw(<<<'SQL'
                famille, domain, grouping(famille, domain) as rang,
                count(distinct campus_id) as sites, count(*) as formations,
                min(domain_name) as nom, min(title) as exemple,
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

    /** @return array{lien:?string,compte:?string} */
    private function proposition(?object $offre, string $domaines): array
    {
        if (! $offre || $domaines === '') {
            return ['lien' => null, 'compte' => null];
        }

        return [
            'lien' => AdressesPubliques::annuaire(['domaine' => $domaines]),
            'compte' => $offre->formations.($offre->formations > 1 ? ' formations' : ' formation')
                .' · '.$offre->sites.($offre->sites > 1 ? ' sites' : ' site'),
        ];
    }
}
