<?php

use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Fixtures\JeuEcoles;

/*
 * La matrice d'isolation : pour chaque compte du jeu partagé, ce qu'il peut voir et proposer,
 * écrit en dur (jamais déduit de la logique testée). Rappel du jeu : A (A1, A2 ; A3 retiré),
 * B (B1, B2 ; B3 dans la corbeille), C (C1 en brouillon), D (dans la corbeille, avec D1).
 */

dataset('matrice d\'isolation', [
    'administrateur sans mandat' => ['administrateur sans mandat', [], []],
    'relais sans mandat' => ['relais sans mandat', [], []],
    'compte sans rien' => ['sans rien', [], []],
    'directeur de A' => ['directeur de A', ['A'], ['A1', 'A2']],
    'directeur du seul site A1' => ['directeur de A1', [], ['A1']],
    'gestionnaire de A1' => ['gestionnaire de A1', [], ['A1']],
    'directeur des deux sites de B' => ['directeur de B', [], ['B1', 'B2']],
    'compte mixte : gestionnaire de A1 et directeur de B' => ['mixte gestionnaire A1 et directeur B', ['B'], ['A1', 'B1', 'B2']],
    'directeur de A suspendu' => ['directeur de A suspendu', [], []],
    'directeur de A retiré' => ['directeur de A retiré', [], []],
    'administrateur et gestionnaire de B1' => ['administrateur et gestionnaire de B1', [], ['B1']],
    'directeur d\'un établissement supprimé' => ['directeur de D supprimé', [], []],
]);

it('limite chaque compte à ses établissements et ses sites, pour voir comme pour proposer', function (string $compte, array $etablissements, array $sites) {
    $jeu = JeuEcoles::creer();
    $gate = Gate::forUser($jeu->comptes[$compte]);

    foreach (['view', 'propose'] as $geste) {
        $autorises = $jeu->autorises(fn (Institution|Campus $ressource): bool => $gate->allows($geste, $ressource));

        expect($autorises['etablissements'])->toBe($etablissements, "établissements ($geste)")
            ->and($autorises['sites'])->toBe($sites, "sites ($geste)");
    }
})->with('matrice d\'isolation');

it('renvoie par visiblesPar exactement les mêmes ressources que la matrice', function (string $compte, array $etablissements, array $sites) {
    $jeu = JeuEcoles::creer();
    $compte = $jeu->comptes[$compte];

    expect($jeu->etiquettes(Institution::query()->visiblesPar($compte)->get()))->toBe($etablissements)
        ->and($jeu->etiquettes(Campus::query()->visiblesPar($compte)->get()))->toBe($sites);
})->with('matrice d\'isolation');

it('ne contient une ressource dans visiblesPar que si la Policy view l\'autorise', function () {
    $jeu = JeuEcoles::creer();

    foreach ($jeu->comptes as $nom => $compte) {
        $etablissements = Institution::query()->visiblesPar($compte)->pluck('id');
        $sites = Campus::query()->visiblesPar($compte)->pluck('id');

        foreach (Institution::withTrashed()->get() as $etablissement) {
            expect($etablissements->contains($etablissement->id))
                ->toBe($compte->can('view', $etablissement), "$nom × établissement {$jeu->etiquettes([$etablissement])[0]}");
        }

        foreach (Campus::withTrashed()->get() as $site) {
            expect($sites->contains($site->id))
                ->toBe($compte->can('view', $site), "$nom × site {$jeu->etiquettes([$site])[0]}");
        }
    }
});

it('lit chaque portée en une seule requête, sans sous-requête par résultat', function () {
    $jeu = JeuEcoles::creer();

    foreach ($jeu->comptes as $nom => $compte) {
        foreach ([Institution::class, Campus::class] as $modele) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $resultats = $modele::query()->visiblesPar($compte)->get();
            $resultats->each(fn ($ressource) => $ressource->getKey());

            $requetes = DB::getQueryLog();
            DB::disableQueryLog();

            expect($requetes)->toHaveCount(1, "$nom × $modele")
                ->and($requetes[0]['bindings'])->toContain($compte->getKey());
        }
    }
});

it('ne lit rien sans mandat : la portée reste vide pour un compte jamais enregistré', function () {
    JeuEcoles::creer();
    $fantome = new User;
    $fantome->id = (string) Str::uuid();

    expect(Institution::query()->visiblesPar($fantome)->exists())->toBeFalse()
        ->and(Campus::query()->visiblesPar($fantome)->exists())->toBeFalse();
});
