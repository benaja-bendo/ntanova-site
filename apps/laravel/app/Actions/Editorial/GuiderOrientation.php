<?php

namespace App\Actions\Editorial;

use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\CorrigerRecherche;
use App\Actions\Recherche\Criteres;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use App\Support\Enseignement;
use InvalidArgumentException;

/** Les trois portes par besoin : un enfant, les études après le bac, se former. */
final readonly class GuiderOrientation
{
    public const GUIDES = ['pour-un-enfant', 'apres-le-bac', 'me-former'];

    public function __construct(
        private Couverture $couverture,
        private Orienter $orienter,
        private ChercherSites $recherche,
        private CorrigerRecherche $correction,
    ) {}

    /** @return array<string,mixed> */
    public function handle(string $guide): array
    {
        $page = match ($guide) {
            'pour-un-enfant' => $this->enfant(),
            'apres-le-bac' => $this->apresLeBac(),
            'me-former' => $this->meFormer(),
            default => throw new InvalidArgumentException('Guide inconnu : '.$guide),
        };
        // Un choix qui n’ouvrirait aucune fiche ne s’affiche pas.
        $page['choix'] = array_values(array_filter($page['choix'], fn (array $choix) => $choix['sites']));

        return $page;
    }

    /** @return array<string,mixed> */
    private function enfant(): array
    {
        $niveaux = $this->couverture->niveaux();
        $choix = [];
        foreach (['M' => 'Crèche et maternelle', 'P' => 'Primaire', 'C' => 'Collège', 'L' => 'Lycée', 'T' => 'Technique et professionnel'] as $niveau => $titre) {
            $choix[] = $this->choix($titre, $niveaux[$niveau], ['niveau' => $niveau]);
        }

        return ['titre' => 'Pour un enfant', 'intro' => 'Choisissez le niveau qu’il ou elle prépare.', 'dessin' => 'ecole',
            'description' => 'Trouvez une crèche, une école, un collège ou un lycée pour un enfant au Congo-Brazzaville.', 'choix' => $choix];
    }

    /** @return array<string,mixed> */
    private function apresLeBac(): array
    {
        $diplomes = ['bts', 'licence', 'bachelor', 'master'];
        $requete = CampusProgram::query()->actifs()->whereIn('campus_id', Campus::query()->publiques()->select('id'));
        foreach ($diplomes as $diplome) {
            $requete->selectRaw('count(distinct campus_id) filter (where diploma = ?) as '.$diplome, [$diplome]);
        }
        $comptes = (array) $requete->toBase()->first();
        $choix = [];
        foreach ($diplomes as $diplome) {
            $choix[] = $this->choix(Enseignement::DIPLOMES[$diplome], (int) $comptes[$diplome], ['diplome' => $diplome]);
        }
        $choix[] = $this->choix('Tout le supérieur et les formations', $this->couverture->niveaux()['S'], ['niveau' => 'S']);

        return ['titre' => 'Après le bac', 'intro' => 'Partez d’un diplôme, ou regardez tout le supérieur.', 'dessin' => 'diplome',
            'description' => 'BTS, licence, bachelor, master : trouvez où étudier après le bac au Congo-Brazzaville.', 'choix' => $choix];
    }

    /** @return array<string,mixed> */
    private function meFormer(): array
    {
        $offres = $this->orienter->offres();
        $anglais = $this->recherche->requete($this->correction->retenir(new Criteres(['q' => 'anglais'])))->count();
        $choix = [
            $this->choix('Cours du soir', $offres['rythmes']['soir'], ['rythme' => 'soir']),
            $this->choix('Le week-end', $offres['rythmes']['weekend'], ['rythme' => 'weekend']),
            $this->choix('Anglais', $anglais, ['q' => 'anglais']),
        ];
        foreach (['lettres-langues' => 'Langues', 'informatique' => 'Informatique'] as $domaine => $titre) {
            $choix[] = $this->choix($titre, (int) ($offres['domaines'][$domaine]->sites ?? 0), ['domaine' => $domaine]);
        }
        $choix[] = $this->choix('Technique et professionnel', $this->couverture->niveaux()['T'], ['niveau' => 'T']);

        return ['titre' => 'Se former', 'intro' => 'Un rythme, une langue ou un métier suffisent pour commencer.', 'dessin' => 'matieres',
            'description' => 'Cours du soir, week-end, langues, informatique, métiers : trouvez une formation au Congo-Brazzaville.', 'choix' => $choix];
    }

    /**
     * @param  array<string,string>  $criteres
     * @return array{titre:string,sites:int,lien:string}
     */
    private function choix(string $titre, int $sites, array $criteres): array
    {
        return ['titre' => $titre, 'sites' => $sites, 'lien' => AdressesPubliques::annuaire($criteres)];
    }
}
