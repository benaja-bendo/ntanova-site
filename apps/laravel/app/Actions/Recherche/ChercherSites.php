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

    /** Au plus trois recherches de secours, seulement sur une liste vide.
     * @return array<string,string>
     */
    public function propositions(Criteres $criteres): array
    {
        $termes = $criteres->texte->termes;
        if (count($termes) < 2 || $criteres->texte->debut || $criteres->texte->serie) {
            return [];
        }
        $liens = [];
        foreach (array_slice(array_reverse($termes), 0, 3) as $mot) {
            $correction = implode(' ', array_diff($termes, [$mot]));
            if ($this->requete(new Criteres(array_replace($criteres->valeurs, ['q' => $correction])))->exists()) {
                $liens[$mot] = $criteres->lien(['q' => $correction]);
            }
        }

        return $liens;
    }
}
