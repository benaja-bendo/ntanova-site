<?php

namespace Tests\Fixtures;

use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Factories\CampusFactory;
use Database\Factories\SchoolMembershipFactory;
use Database\Seeders\RoleSeeder;

/**
 * Le jeu partagé des tests d'isolation : quatre établissements, leurs sites et onze comptes.
 *
 * Établissements : A (sites A1, A2 publiés, A3 retiré), B (B1, B2 publiés, B3 dans la corbeille),
 * C (C1, un brouillon, actif), D (dans la corbeille, avec un site D1).
 * Les étiquettes (« A », « A1 »…) servent aux attendus écrits en dur dans les tests.
 */
final class JeuEcoles
{
    /** @var array<string, Institution> */
    public array $etablissements = [];

    /** @var array<string, Campus> */
    public array $sites = [];

    /** @var array<string, User> */
    public array $comptes = [];

    public static function creer(): self
    {
        (new RoleSeeder)->run();

        $jeu = new self;
        $jeu->creerEtablissementsEtSites();
        $jeu->creerComptes();

        return $jeu;
    }

    /**
     * Les étiquettes triées des établissements et des sites du jeu, corbeille comprise, pour lesquels le geste est autorisé.
     *
     * @param  callable(Institution|Campus): bool  $autorise
     * @return array{etablissements: list<string>, sites: list<string>}
     */
    public function autorises(callable $autorise): array
    {
        $retenus = fn (array $ressources): array => collect($ressources)
            ->filter($autorise)
            ->keys()
            ->sort()
            ->values()
            ->all();

        return [
            'etablissements' => $retenus($this->etablissements),
            'sites' => $retenus($this->sites),
        ];
    }

    /**
     * Les étiquettes triées de ce que renvoie une requête.
     *
     * @param  iterable<Institution|Campus>  $ressources
     * @return list<string>
     */
    public function etiquettes(iterable $ressources): array
    {
        $parId = array_flip(array_map(fn (Institution|Campus $ressource) => $ressource->getKey(), $this->etablissements + $this->sites));

        return collect($ressources)->map(fn (Institution|Campus $ressource) => $parId[$ressource->getKey()])->sort()->values()->all();
    }

    private function creerEtablissementsEtSites(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $etiquette) {
            $this->etablissements[$etiquette] = Institution::factory()->create(['name' => "Complexe scolaire $etiquette"]);
        }

        $this->site('A1', 'A', Campus::factory()->publiee());
        $this->site('A2', 'A', Campus::factory()->publiee());
        $this->site('A3', 'A', Campus::factory()->retiree());
        $this->site('B1', 'B', Campus::factory()->publiee());
        $this->site('B2', 'B', Campus::factory()->publiee());
        $this->site('B3', 'B', Campus::factory()->publiee()->supprimee());
        $this->site('C1', 'C', Campus::factory()->brouillon());
        $this->site('D1', 'D', Campus::factory()->publiee());

        $this->etablissements['D']->delete();
    }

    private function site(string $etiquette, string $etablissement, CampusFactory $fabrique): void
    {
        $this->sites[$etiquette] = $fabrique->for($this->etablissements[$etablissement])->create();
    }

    private function creerComptes(): void
    {
        foreach ([
            'administrateur sans mandat', 'relais sans mandat', 'sans rien',
            'directeur de A', 'directeur de A1', 'gestionnaire de A1', 'directeur de B',
            'mixte gestionnaire A1 et directeur B', 'directeur de A suspendu', 'directeur de A retiré',
            'administrateur et gestionnaire de B1', 'directeur de D supprimé',
        ] as $nom) {
            $this->comptes[$nom] = User::factory()->create();
        }

        $this->comptes['administrateur sans mandat']->assignRole(Role::Administrateur->value);
        $this->comptes['relais sans mandat']->assignRole(Role::Relais->value);
        $this->comptes['administrateur et gestionnaire de B1']->assignRole(Role::Administrateur->value);

        $this->mandat('directeur de A')->directeurEtablissement()->for($this->etablissements['A'])->create();
        $this->mandat('directeur de A1')->directeurDuSite($this->sites['A1'])->create();
        $this->mandat('gestionnaire de A1')->gestionnaire($this->sites['A1'])->create();
        // La direction générale de B appartient au compte mixte. Ce compte dirige ses deux sites.
        $this->mandat('directeur de B')->directeurDuSite($this->sites['B1'])->create();
        $this->mandat('directeur de B')->directeurDuSite($this->sites['B2'])->create();
        $this->mandat('mixte gestionnaire A1 et directeur B')->gestionnaire($this->sites['A1'])->create();
        $this->mandat('mixte gestionnaire A1 et directeur B')->directeurEtablissement()->for($this->etablissements['B'])->create();
        $this->mandat('directeur de A suspendu')->directeurDuSite($this->sites['A2'])->suspendu()->create();
        $this->mandat('directeur de A retiré')->directeurEtablissement()->for($this->etablissements['A'])->retire()->create();
        $this->mandat('administrateur et gestionnaire de B1')->gestionnaire($this->sites['B1'])->create();
        $this->mandat('directeur de D supprimé')->directeurEtablissement()->for($this->etablissements['D'])->create();
    }

    private function mandat(string $compte): SchoolMembershipFactory
    {
        return SchoolMembership::factory()->for($this->comptes[$compte]);
    }
}
