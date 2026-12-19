<?php

use App\Actions\Mandats\RetirerMandat;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Policies\CampusPolicy;
use App\Policies\InstitutionPolicy;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Gate;

/**
 * Une école de deux sites et une personne dotée du mandat décrit par l'état de la fabrique.
 *
 * @return array{user: User, institution: Institution, site: Campus, voisin: Campus}
 */
function ecoleEtMandat(?string $etat, mixed ...$arguments): array
{
    $institution = Institution::factory()->create();
    $site = Campus::factory()->publiee()->for($institution)->create();
    $voisin = Campus::factory()->publiee()->for($institution)->create();
    $user = User::factory()->create();

    if ($etat !== null) {
        $fabrique = SchoolMembership::factory()->for($user)->for($institution);
        $fabrique = match ($etat) {
            'directeur établissement' => $fabrique->directeurEtablissement(),
            'directeur de site' => $fabrique->directeurDuSite($site),
            'gestionnaire' => $fabrique->gestionnaire($site),
            'directeur suspendu' => $fabrique->directeurEtablissement()->suspendu(),
            'gestionnaire retiré' => $fabrique->gestionnaire($site)->retire(),
        };
        $fabrique->create();
    }

    return compact('user', 'institution', 'site', 'voisin');
}

/**
 * @return array<string, bool>
 */
function droits(User $user, string $capacite, Institution $institution, Campus $site, Campus $voisin): array
{
    return [
        'établissement' => $user->can($capacite, $institution),
        'site' => $user->can($capacite, $site),
        'voisin' => $user->can($capacite, $voisin),
    ];
}

it('donne à chaque mandat exactement son périmètre, pour voir comme pour proposer', function (?string $etat, array $attendu) {
    ['user' => $user, 'institution' => $institution, 'site' => $site, 'voisin' => $voisin] = ecoleEtMandat($etat);

    expect(droits($user, 'view', $institution, $site, $voisin))->toBe($attendu)
        ->and(droits($user, 'propose', $institution, $site, $voisin))->toBe($attendu);
})->with([
    'directeur de l\'établissement' => ['directeur établissement', ['établissement' => true, 'site' => true, 'voisin' => true]],
    'directeur d\'un site' => ['directeur de site', ['établissement' => false, 'site' => true, 'voisin' => false]],
    'gestionnaire de page' => ['gestionnaire', ['établissement' => false, 'site' => true, 'voisin' => false]],
    'mandat suspendu' => ['directeur suspendu', ['établissement' => false, 'site' => false, 'voisin' => false]],
    'mandat retiré' => ['gestionnaire retiré', ['établissement' => false, 'site' => false, 'voisin' => false]],
    'aucun mandat' => [null, ['établissement' => false, 'site' => false, 'voisin' => false]],
]);

it('ne donne rien sur un site retiré ou supprimé, ni sur un établissement supprimé', function (string $cas) {
    ['user' => $user, 'institution' => $institution, 'site' => $site] = ecoleEtMandat('directeur établissement');

    match ($cas) {
        'site retiré' => $site->update(['publication' => 'retiree', 'retired_at' => now()]),
        'site supprimé' => $site->delete(),
        'établissement supprimé' => $institution->delete(),
    };

    expect($user->can('view', $site->fresh() ?? $site))->toBeFalse()
        ->and($user->can('propose', $site))->toBeFalse();

    if ($cas === 'établissement supprimé') {
        expect($user->can('view', $institution))->toBeFalse()
            ->and($user->can('propose', $institution))->toBeFalse();
    }
})->with(['site retiré', 'site supprimé', 'établissement supprimé']);

it('garde un site en brouillon accessible à son gestionnaire', function () {
    $campus = Campus::factory()->brouillon()->create();
    $user = SchoolMembership::factory()->gestionnaire($campus)->create()->user;

    expect($user->can('propose', $campus))->toBeTrue();
});

it('n\'ouvre rien à un compte dont le mandat est celui d\'une autre école', function () {
    ['site' => $siteA, 'institution' => $ecoleA] = ecoleEtMandat(null);
    $mandatB = SchoolMembership::factory()->directeurEtablissement()->create();

    expect($mandatB->user->can('view', $siteA))->toBeFalse()
        ->and($mandatB->user->can('propose', $ecoleA))->toBeFalse();
});

it('isole un compte directeur de l\'école B et gestionnaire de l\'école A', function () {
    $ecoleA = Institution::factory()->create();
    $siteA = Campus::factory()->for($ecoleA)->create();
    $autreSiteA = Campus::factory()->for($ecoleA)->create();
    $ecoleB = Institution::factory()->create();
    $sitesB = Campus::factory()->count(2)->for($ecoleB)->create();
    $user = User::factory()->create();
    SchoolMembership::factory()->for($user)->gestionnaire($siteA)->create();
    SchoolMembership::factory()->for($user)->for($ecoleB)->directeurEtablissement()->create();

    expect($user->can('propose', $siteA))->toBeTrue()
        ->and($user->can('propose', $autreSiteA))->toBeFalse()
        ->and($user->can('propose', $ecoleA))->toBeFalse()
        ->and($user->can('propose', $ecoleB))->toBeTrue()
        ->and($sitesB->every(fn (Campus $site) => $user->can('propose', $site)))->toBeTrue();
});

it('relit les mandats en base : un retrait vaut dès l\'appel suivant sur le même objet utilisateur', function () {
    ['user' => $user, 'site' => $site] = ecoleEtMandat('gestionnaire');
    $user->load('schoolMemberships');

    expect($user->can('propose', $site))->toBeTrue();

    app(RetirerMandat::class)->handle($user->schoolMemberships->sole(), 'Départ de l\'école');

    expect($user->can('propose', $site))->toBeFalse()
        ->and($user->can('view', $site))->toBeFalse();
});

it('ne donne aucun droit implicite au rôle global administrateur', function () {
    $this->seed(RoleSeeder::class);
    ['user' => $user, 'institution' => $institution, 'site' => $site] = ecoleEtMandat(null);
    $user->assignRole(Role::Administrateur->value);

    expect($user->can('view', $site))->toBeFalse()
        ->and($user->can('propose', $institution))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $site))->toBeFalse();
});

it('enregistre une seule Policy par modèle, sans passe-droit global', function () {
    expect(Gate::getPolicyFor(Campus::class))->toBeInstanceOf(CampusPolicy::class)
        ->and(Gate::getPolicyFor(Institution::class))->toBeInstanceOf(InstitutionPolicy::class)
        ->and(method_exists(CampusPolicy::class, 'before'))->toBeFalse()
        ->and(method_exists(InstitutionPolicy::class, 'before'))->toBeFalse();
});

it('distingue la vie interne du site et sa publication', function (string $etat) {
    ['user' => $user, 'site' => $site, 'voisin' => $voisin] = ecoleEtMandat('directeur établissement');
    $site->update(['publication' => $etat, 'retired_at' => $etat === 'retiree' ? now() : null]);
    expect($user->can('entrer', $site))->toBeTrue();
    expect($user->can('propose', $site))->toBe($etat !== 'retiree');

    $site->forceFill(['private_status' => 'suspendu'])->save();
    expect($user->can('entrer', $site))->toBeFalse();
    expect($user->can('propose', $site))->toBeFalse();
    expect($site->fresh()->publication->value)->toBe($etat);
    expect($user->can('entrer', $voisin))->toBeTrue();
    expect(Campus::directedBy($user)->pluck('id')->all())->toBe([$voisin->id]);
    $voisin->delete();
    expect($user->can('entrer', $voisin))->toBeFalse();
})->with(['brouillon', 'publiee', 'retiree']);

it('un retrait de mandat retire aussi le droit d’entrer', function () {
    ['user' => $user, 'site' => $site] = ecoleEtMandat('gestionnaire retiré');
    expect($user->can('entrer', $site))->toBeFalse();
});

it('un lien de personnel ne donne aucun droit de vitrine, même en présence d’un autre rôle', function () {
    ['user' => $user, 'site' => $site] = ecoleEtMandat('gestionnaire');
    $mandat = SchoolMembership::factory()->gestionnaire($site)->for($user)->create(['role' => 'personnel']);
    expect($user->can('entrer', [$site, $mandat]))->toBeTrue();
    expect($user->can('view', [$site, $mandat]))->toBeFalse();
    expect($user->can('propose', [$site, $mandat]))->toBeFalse();
    expect(Campus::visiblesPar($user, $mandat)->exists())->toBeFalse();
    expect($user->can('propose', [$site, $user->schoolMemberships()->where('role', 'gestionnaire_de_page')->sole()]))->toBeTrue();
    expect(User::factory()->create()->can('entrer', [$site, $mandat]))->toBeFalse();
});
