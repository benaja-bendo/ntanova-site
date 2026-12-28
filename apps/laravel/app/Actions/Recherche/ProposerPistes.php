<?php

namespace App\Actions\Recherche;

/**
 * Quand aucune page ne répond : quelques recherches voisines, chacune avec le nombre de sites que son lien ouvre.
 * Rien n’est élargi tout seul, et rien n’est dit des écoles qui ne sont pas dans l’annuaire.
 */
final readonly class ProposerPistes
{
    /** Au-delà, une autre ville de plus n’aide pas à choisir. */
    private const VILLES = 2;

    private const LIEUX = ['ou', 'quartier', 'arrondissement', 'ville'];

    public function __construct(private ChercherSites $recherche, private CompterParVille $compte) {}

    /**
     * @param  Criteres  $base  la recherche tapée, corrections sûres comprises
     * @return array{raison:?string,liens:list<array{libelle:string,lien:string,total:int}>}
     */
    public function pour(Criteres $criteres, Criteres $base): array
    {
        $liens = [];
        $essayer = function (string $libelle, array $changements) use (&$liens, $base): bool {
            $lus = new Criteres(array_filter(array_replace($base->valeurs, $changements), filled(...)));
            $total = $this->recherche->requete($lus)->toBase()->getCountForPagination();
            if ($total) {
                $liens[] = ['libelle' => $libelle, 'lien' => $base->affiner([...$changements, 'exact' => null]), 'total' => $total];
            }

            return $total > 0;
        };
        $q = $base->valeur('q');
        $lieux = array_filter(array_intersect_key($base->valeurs, array_flip(self::LIEUX)));
        $filtres = array_diff_key(array_intersect_key($base->valeurs, Criteres::FACETTES), $lieux);
        $raison = null;

        if ($base->valeur('cadre') && $essayer('Chercher hors de la zone de la carte', ['cadre' => null])) {
            $raison = 'Rien ne répond dans la zone de carte choisie, où seules les fiches avec un point sont retenues.';
        }
        $this->sansUnMot($criteres, $base, $essayer);
        if ($base->texte->classe) {
            $essayer('Chercher « primaire »', ['q' => implode(' ', ['primaire', ...$base->texte->termes])]);
        }
        if ($q !== '' && $filtres && $essayer('Chercher « '.$q.' » sans les filtres', array_fill_keys([...array_keys($filtres), 'cadre'], null))) {
            $raison ??= 'Des pages répondent à vos mots, mais pas avec tous ces filtres.';
        }
        if ($lieux && $q !== '') {
            $essayer('Voir les écoles · '.str_replace(',', ', ', implode(' · ', $lieux)), ['q' => null]);
        }
        if ($lieux && ($q !== '' || $filtres) && $this->ailleurs($base, $lieux, $essayer)) {
            $raison ??= 'Des pages répondent dans une autre ville, pas dans ce lieu.';
        }

        return ['raison' => $raison, 'liens' => $liens];
    }

    /** @param callable(string,array<string,?string>):bool $essayer */
    private function sansUnMot(Criteres $criteres, Criteres $base, callable $essayer): void
    {
        $termes = $base->texte->termes;
        if (count($termes) < 2 || $base->texte->debut || $base->texte->serie) {
            return;
        }
        foreach (array_slice(array_reverse($termes), 0, 3) as $mot) {
            $reste = TexteRecherche::remplacer($base->valeur('q'), [$mot => '']);
            if (in_array($mot, (new TexteRecherche($reste))->termes, true)) {
                $reste = implode(' ', array_diff($termes, [$mot]));
            }
            $essayer($base->valeur('q') === $criteres->valeur('q') ? 'Chercher sans « '.$mot.' »' : 'Chercher « '.$reste.' »', ['q' => $reste]);
        }
    }

    /**
     * La même demande, dans les villes qui y répondent le mieux ; partout quand il y en a davantage.
     *
     * @param  array<string,string>  $lieux
     * @param  callable(string,array<string,?string>):bool  $essayer
     */
    private function ailleurs(Criteres $base, array $lieux, callable $essayer): bool
    {
        $sansLieu = [...array_fill_keys(array_keys($lieux), null), 'cadre' => null];
        $villes = $this->compte->selon(new Criteres(array_filter(array_replace($base->valeurs, $sansLieu), filled(...))));
        $quoi = $base->valeur('q') === '' ? 'Même recherche' : 'Chercher « '.$base->valeur('q').' »';
        foreach (array_slice($villes, 0, self::VILLES) as $ville) {
            $essayer($quoi.' à '.$ville['nom'], [...$sansLieu, 'ville' => $ville['nom']]);
        }
        if (count($villes) > self::VILLES) {
            $essayer($quoi.' partout', $sansLieu);
        }

        return $villes !== [];
    }
}
