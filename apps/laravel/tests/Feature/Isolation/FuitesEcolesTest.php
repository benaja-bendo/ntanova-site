<?php

use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\JeuEcoles;

/*
 * Chaque test porte le nom du défaut qu'il détecterait. Jeu partagé : voir JeuEcoles.
 * Le compte mixte est gestionnaire de A1 et directeur de tout B (donc de B1 et B2).
 */

const MIXTE = 'mixte gestionnaire A1 et directeur B';

function mandatDe(User $compte, Institution $etablissement): SchoolMembership
{
    return SchoolMembership::query()->where('user_id', $compte->id)->where('institution_id', $etablissement->id)->sole();
}

it('ne donne au compte mixte aucun droit sur A2, A3, C1 ni D1, ni sur A, C et D', function () {
    $jeu = JeuEcoles::creer();
    $mixte = $jeu->comptes[MIXTE];

    foreach (['A2', 'A3', 'C1', 'D1', 'B3'] as $site) {
        expect($mixte->can('view', $jeu->sites[$site]))->toBeFalse($site)
            ->and($mixte->can('propose', $jeu->sites[$site]))->toBeFalse($site);
    }

    foreach (['A', 'C', 'D'] as $etablissement) {
        expect($mixte->can('view', $jeu->etablissements[$etablissement]))->toBeFalse($etablissement)
            ->and($mixte->can('propose', $jeu->etablissements[$etablissement]))->toBeFalse($etablissement);
    }
});

it('n\'ouvre pas B1 avec le seul mandat de A1, ni A2 avec le seul mandat de B', function () {
    $jeu = JeuEcoles::creer();

    expect($jeu->comptes['gestionnaire de A1']->can('propose', $jeu->sites['B1']))->toBeFalse()
        ->and($jeu->comptes['directeur de A1']->can('view', $jeu->sites['B1']))->toBeFalse()
        ->and($jeu->comptes['directeur de B']->can('propose', $jeu->sites['A2']))->toBeFalse()
        ->and($jeu->comptes['directeur de B']->can('view', $jeu->sites['A1']))->toBeFalse();
});

it('laisse intact le mandat de A1 quand le mandat de B du compte mixte est suspendu puis retiré', function () {
    $jeu = JeuEcoles::creer();
    $mixte = $jeu->comptes[MIXTE];
    $mandatB = mandatDe($mixte, $jeu->etablissements['B']);

    app(SuspendreMandat::class)->handle($mandatB, 'Contrôle en cours');

    expect($mixte->can('propose', $jeu->sites['A1']))->toBeTrue()
        ->and($mixte->can('propose', $jeu->sites['B1']))->toBeFalse()
        ->and($mixte->can('view', $jeu->etablissements['B']))->toBeFalse();

    app(RetirerMandat::class)->handle($mandatB, 'Départ de l\'école B');

    expect($mixte->can('propose', $jeu->sites['A1']))->toBeTrue()
        ->and($mixte->can('propose', $jeu->sites['B2']))->toBeFalse()
        ->and($jeu->etiquettes(Campus::query()->visiblesPar($mixte)->get()))->toBe(['A1']);
});

it('ne change rien pour B ni pour le mandat de A1 quand un mandat de A est retiré', function () {
    $jeu = JeuEcoles::creer();
    $avant = fn () => collect($jeu->comptes)->only(['directeur de B', 'gestionnaire de A1', MIXTE, 'directeur de A1'])
        ->map(fn (User $compte) => [
            $jeu->etiquettes(Institution::query()->visiblesPar($compte)->get()),
            $jeu->etiquettes(Campus::query()->visiblesPar($compte)->get()),
        ])->all();
    $attendu = $avant();

    app(RetirerMandat::class)->handle(mandatDe($jeu->comptes['directeur de A'], $jeu->etablissements['A']), 'Fin de mission');

    expect($avant())->toBe($attendu)
        ->and($jeu->comptes['directeur de A']->can('view', $jeu->sites['A2']))->toBeFalse();
});

it('ne contamine pas deux comptes qui alternent sur la même instance de Gate et le même cache de rôles', function () {
    $jeu = JeuEcoles::creer();
    $gate = app(Illuminate\Contracts\Auth\Access\Gate::class);
    $a = $jeu->comptes['directeur de A'];
    $b = $jeu->comptes['directeur de B'];
    $admin = $jeu->comptes['administrateur sans mandat'];

    foreach (range(1, 3) as $tour) {
        expect($gate->forUser($a)->allows('view', $jeu->sites['A2']))->toBeTrue("tour $tour")
            ->and($gate->forUser($b)->allows('view', $jeu->sites['A2']))->toBeFalse("tour $tour")
            ->and($gate->forUser($admin)->allows('view', $jeu->sites['A2']))->toBeFalse("tour $tour")
            ->and($admin->hasRole(Role::Administrateur->value))->toBeTrue()
            ->and($gate->forUser($b)->allows('view', $jeu->sites['B2']))->toBeTrue("tour $tour")
            ->and($gate->forUser($a)->allows('view', $jeu->sites['B2']))->toBeFalse("tour $tour");
    }

    $this->actingAs($a);
    expect(Gate::allows('view', $jeu->sites['A1']))->toBeTrue();
    $this->actingAs($b);
    expect(Gate::allows('view', $jeu->sites['A1']))->toBeFalse()
        ->and(Gate::allows('view', $jeu->sites['B1']))->toBeTrue();
});

it('refuse sans erreur ni fuite un site ou un établissement dont l\'identifiant n\'existe pas', function () {
    $jeu = JeuEcoles::creer();
    $directeurB = $jeu->comptes['directeur de B'];
    $absent = new Campus;
    $absent->id = (string) Str::uuid();
    $absent->institution_id = $jeu->etablissements['B']->id;
    $absentEtablissement = new Institution;
    $absentEtablissement->id = (string) Str::uuid();

    foreach ($jeu->comptes as $nom => $compte) {
        expect($compte->can('view', $absent))->toBeFalse($nom)
            ->and($compte->can('propose', $absent))->toBeFalse($nom)
            ->and($compte->can('view', $absentEtablissement))->toBeFalse($nom)
            ->and($compte->can('propose', new Campus))->toBeFalse($nom)
            ->and($compte->can('propose', new Institution))->toBeFalse($nom);
    }

    $reponse = Gate::forUser($directeurB)->inspect('view', $absent);

    expect($reponse->allowed())->toBeFalse()
        ->and((string) $reponse->message())->not->toContain($absent->id);
});

it('ne laisse pas un site d\'une autre école devenir accessible parce que son établissement a été falsifié sur le modèle', function () {
    $jeu = JeuEcoles::creer();
    $directeurB = $jeu->comptes['directeur de B'];
    $a2Falsifie = Campus::query()->findOrFail($jeu->sites['A2']->id);
    $a2Falsifie->institution_id = $jeu->etablissements['B']->id;

    expect($directeurB->can('view', $a2Falsifie))->toBeFalse()
        ->and($directeurB->can('propose', $a2Falsifie))->toBeFalse();
});

it('n\'ouvre aucune capacité d\'école au rôle administrateur ou relais, même sans cache de permissions', function (string $compte, Role $role) {
    $jeu = JeuEcoles::creer();
    $utilisateur = $jeu->comptes[$compte];
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($utilisateur->hasRole($role->value))->toBeTrue()
        ->and($utilisateur->schoolMemberships()->count())->toBe(0);

    foreach ([...$jeu->etablissements, ...$jeu->sites] as $etiquette => $ressource) {
        expect($utilisateur->can('view', $ressource))->toBeFalse($etiquette)
            ->and($utilisateur->can('propose', $ressource))->toBeFalse($etiquette);
    }
})->with([
    'administrateur' => ['administrateur sans mandat', Role::Administrateur],
    'relais' => ['relais sans mandat', Role::Relais],
]);

it('ne donne plus rien au gestionnaire d\'un site retiré ou supprimé, et rien de plus sur les autres sites', function (string $cas) {
    $jeu = JeuEcoles::creer();
    $gestionnaire = $jeu->comptes['gestionnaire de A1'];

    expect($gestionnaire->can('propose', $jeu->sites['A1']))->toBeTrue();

    match ($cas) {
        'retiré' => $jeu->sites['A1']->update(['publication' => 'retiree', 'retired_at' => now()]),
        'supprimé' => $jeu->sites['A1']->delete(),
    };

    foreach (['A1', 'A2', 'A3', 'B1'] as $site) {
        expect($gestionnaire->can('view', $jeu->sites[$site]))->toBeFalse("$cas × $site")
            ->and($gestionnaire->can('propose', $jeu->sites[$site]))->toBeFalse("$cas × $site");
    }

    expect($gestionnaire->can('view', $jeu->etablissements['A']))->toBeFalse()
        ->and(Campus::query()->visiblesPar($gestionnaire)->exists())->toBeFalse();
})->with(['retiré', 'supprimé']);

it('refuse d\'accorder un mandat sur le site d\'une autre école, par l\'Action comme par la base', function (RoleEcole $role) {
    $jeu = JeuEcoles::creer();
    $compte = $jeu->comptes['sans rien'];
    $journalAvant = Activity::query()->count();

    expect(fn () => app(AccorderMandat::class)->handle($compte, $role, $jeu->etablissements['A'], $jeu->sites['B1']))
        ->toThrow(MandatImpossible::class, 'n’appartient pas');

    refuseParLaBase(fn () => SchoolMembership::factory()->for($compte)->create([
        'institution_id' => $jeu->etablissements['A']->id,
        'campus_id' => $jeu->sites['B1']->id,
        'role' => $role,
        'status' => StatutMandat::Actif,
    ]));

    expect($compte->schoolMemberships()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe($journalAvant)
        ->and($compte->can('view', $jeu->sites['B1']))->toBeFalse()
        ->and($compte->can('view', $jeu->sites['A1']))->toBeFalse();
})->with([
    'gestionnaire' => RoleEcole::GestionnaireDePage,
    'directeur de site' => RoleEcole::Directeur,
]);
