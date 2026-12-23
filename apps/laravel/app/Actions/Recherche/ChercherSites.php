<?php

namespace App\Actions\Recherche;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\GeoDivision;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ChercherSites
{
    public function __construct(private TrouverFormation $formation) {}

    /** @return Builder<Campus> */
    public function requete(Criteres $criteres, bool $connexes = false): Builder
    {
        $sites = Campus::query()->publiques()->join('institutions as ecole', 'campuses.institution_id', '=', 'ecole.id')
            ->select(['campuses.id', 'institution_id', 'label', 'public_slug', 'public_number', 'city', 'district', 'neighbourhood',
                'landmark', 'latitude', 'longitude', 'position_source', 'surveyed_at', 'ecole.name as nom', 'ecole.kind as statut'])
            ->with(['institution:id,name,brand_colour,emblem', 'cycles' => fn ($q) => $q->actifs()->select(['campus_id', 'cycle'])]);
        foreach (['ville' => 'city', 'arrondissement' => 'district'] as $cle => $champ) {
            if ($noms = $criteres->choix($cle)) {
                $sites->whereIn(DB::raw(TexteRecherche::sql($champ)), array_map(TexteRecherche::normaliser(...), $noms));
            }
        }
        if ($quartiers = $criteres->choix('quartier')) {
            $noms = array_map(TexteRecherche::normaliser(...), $quartiers);
            $sites->where(fn ($q) => $q->whereIn(DB::raw(TexteRecherche::sql('neighbourhood')), $noms)
                ->orWhereIn('division_id', GeoDivision::query()->where('level', 4)->whereIn(DB::raw(TexteRecherche::sql('name')), $noms)->select('id')));
        }
        if ($types = $criteres->choix('type')) {
            $sites->whereIn('ecole.kind', $types);
        }
        if ($lieu = $criteres->valeur('ou')) {
            $localisation = TexteRecherche::sql("concat_ws(' ',city,district,neighbourhood,landmark)");
            foreach (explode(' ', TexteRecherche::normaliser($lieu)) as $mot) {
                $sites->whereRaw("strpos(' ' || $localisation, ?) > 0", [' '.$mot]);
            }
        }
        if ($cadre = $criteres->valeur('cadre')) {
            [$ouest,$sud,$est,$nord] = explode(',', $cadre);
            $sites->whereBetween('longitude', [$ouest, $est])->whereBetween('latitude', [$sud, $nord]);
        }
        if ($cycles = $criteres->cycles()) {
            $sites->whereHas('cycles', fn ($q) => $q->actifs()->whereIn('cycle', $cycles));
        }
        $this->formation->appliquer($sites, $criteres, $connexes);
        if ($criteres->valeur('tri') === 'nom') {
            $sites->orderByRaw(TexteRecherche::sql('ecole.name'));
        } else {
            if ($criteres->valeur('tri') === '' && $mots = $criteres->texte->mots) {
                // Une école qui porte ces mots passe avant celle qui les a dans son repère ou son adresse.
                $nom = TexteRecherche::sql("concat_ws(' ',ecole.name,ecole.acronym,campuses.label)");
                $sites->orderByRaw('('.implode(' + ', array_fill(0, count($mots), "(strpos(' ' || $nom, ?) > 0)::int")).') desc',
                    array_map(fn (string $mot): string => ' '.$mot, $mots));
            }
            $sites->orderByDesc('campuses.updated_at');
        }

        return $sites->orderBy('public_number');
    }

    /** @return array<string,array<string,string>> */
    public function filtres(): array
    {
        $lieux = Campus::query()->publiques()->select(['city', 'district'])->distinct()->orderBy('city')->get();
        $options = fn ($valeurs) => $valeurs->filter()->unique()->sort()->mapWithKeys(fn ($valeur) => [$valeur => $valeur])->all();
        $domaines = CampusProgram::query()->actifs()->select(['domain', 'domain_name'])->distinct()->whereNotNull('domain')
            ->whereIn('campus_id', Campus::query()->publiques()->select('id'))
            ->orderBy('domain_name')->pluck('domain_name', 'domain')->filter()->all();

        return [
            'niveau' => Criteres::NIVEAUX, 'ville' => $options($lieux->pluck('city')), 'arrondissement' => $options($lieux->pluck('district')),
            'quartier' => [], 'type' => Enseignement::TYPES, 'serie' => array_combine($series = ['a', 'c', 'd', 'e', 'f', 'f1', 'f2', 'f3', 'f4', 'g', 'g1', 'g2', 'g3', 'h'], array_map('strtoupper', $series)),
            'diplome' => Enseignement::DIPLOMES, 'domaine' => $domaines, 'rythme' => Enseignement::RYTHMES, 'frais' => Criteres::FRAIS,
        ];
    }

    /** Au plus sept recherches de secours, seulement sur une liste vide. Chacune mène à au moins une école.
     * @param  Criteres  $base  la recherche tapée, corrections sûres comprises
     * @return array<string,string> l'adresse, par libellé
     */
    public function pistes(Criteres $criteres, Criteres $base): array
    {
        $liens = [];
        $essayer = function (string $libelle, array $changements) use (&$liens, $base): void {
            $lus = new Criteres(array_filter(array_replace($base->valeurs, $changements), filled(...)));
            if ($this->requete($lus)->exists()) {
                $liens[$libelle] = $base->lien([...$changements, 'exact' => null]);
            }
        };
        $termes = $base->texte->termes;
        if (count($termes) > 1 && ! $base->texte->debut && ! $base->texte->serie) {
            foreach (array_slice(array_reverse($termes), 0, 3) as $mot) {
                $reste = TexteRecherche::remplacer($base->valeur('q'), [$mot => '']);
                if (in_array($mot, (new TexteRecherche($reste))->termes, true)) {
                    $reste = implode(' ', array_diff($termes, [$mot]));
                }
                $essayer($base->valeur('q') === $criteres->valeur('q') ? 'Chercher sans « '.$mot.' »' : 'Chercher « '.$reste.' »', ['q' => $reste]);
            }
        }
        if ($base->texte->classe) {
            $essayer('Chercher « primaire »', ['q' => implode(' ', ['primaire', ...$termes])]);
        }
        $lieux = array_filter(array_intersect_key($base->valeurs, array_flip(['ou', 'quartier', 'arrondissement', 'ville'])));
        $q = $base->valeur('q');
        if ($q !== '' && $filtres = array_diff_key(array_intersect_key($base->valeurs, ['cadre' => '', ...Criteres::FACETTES]), $lieux)) {
            $essayer('Chercher « '.$q.' » sans les filtres', array_fill_keys(array_keys($filtres), null));
        }
        if ($lieux && $q !== '') {
            $essayer('Voir les écoles · '.str_replace(',', ', ', implode(' · ', $lieux)), ['q' => null]);
        }
        if ($lieux && array_diff_key(array_intersect_key($base->valeurs, ['q' => '', ...Criteres::FACETTES]), $lieux)) {
            $essayer($q === '' ? 'Chercher partout' : 'Chercher « '.$q.' » partout', [...array_fill_keys(array_keys($lieux), null), 'cadre' => null]);
        }

        return $liens;
    }
}
