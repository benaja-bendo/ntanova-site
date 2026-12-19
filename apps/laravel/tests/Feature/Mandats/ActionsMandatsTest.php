<?php

use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetablirMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

function accorder(User $compte, RoleEcole $role, Institution $institution, ?Campus $site = null, ?User $auteur = null): SchoolMembership
{
    return app(AccorderMandat::class)->handle($compte, $role, $institution, $site, $auteur);
}

it('accorde un mandat actif, daté, avec son auteur', function () {
    $compte = User::factory()->create();
    $auteur = User::factory()->create();
    $site = Campus::factory()->create();

    $mandat = accorder($compte, RoleEcole::GestionnaireDePage, $site->institution, $site, $auteur);

    expect($mandat->exists)->toBeTrue()
        ->and($mandat->status)->toBe(StatutMandat::Actif)
        ->and($mandat->campus_id)->toBe($site->id)
        ->and($mandat->granted_by)->toBe($auteur->id)
        ->and($mandat->granted_at)->not->toBeNull()
        ->and($compte->can('propose', $site))->toBeTrue();
});

it('refuse un octroi direct de direction, y compris depuis la console', function () {
    $institution = Institution::factory()->create();
    foreach ([null, compteAdministrateur()] as $auteur) {
        expect(fn () => accorder(User::factory()->create(), RoleEcole::Directeur, $institution, null, $auteur))
            ->toThrow(MandatImpossible::class, 'nomination');
    }
    expect(SchoolMembership::count())->toBe(0);
});

it('rejoue un octroi sans doublon ni nouvelle entrée de journal', function () {
    $compte = User::factory()->create();
    $institution = Institution::factory()->create();

    $premier = accorder($compte, RoleEcole::ResponsableDePage, $institution);
    $second = accorder($compte, RoleEcole::ResponsableDePage, $institution);

    expect($second->is($premier))->toBeTrue()
        ->and(SchoolMembership::query()->count())->toBe(1)
        ->and(Activity::query()->where('log_name', 'mandats')->count())->toBe(1);
});

it('refuse de rejouer un octroi quand le mandat existe mais qu\'il est suspendu, puis le rouvre après un retrait', function () {
    $compte = User::factory()->create();
    $institution = Institution::factory()->create();
    $mandat = accorder($compte, RoleEcole::ResponsableDePage, $institution);
    app(SuspendreMandat::class)->handle($mandat, 'Vérification en cours');

    expect(fn () => accorder($compte, RoleEcole::ResponsableDePage, $institution))
        ->toThrow(MandatImpossible::class, 'suspendu');

    app(RetirerMandat::class)->handle($mandat, 'Fin de mission');

    expect(accorder($compte, RoleEcole::ResponsableDePage, $institution)->is($mandat))->toBeFalse()
        ->and(SchoolMembership::query()->count())->toBe(2);
});

it('refuse d\'accorder sur un site hors de l\'établissement, retiré, supprimé, ou un établissement supprimé', function (string $cas, string $message) {
    $compte = User::factory()->create();
    $site = Campus::factory()->create();
    $institution = $site->institution;
    $role = RoleEcole::Directeur;

    match ($cas) {
        'hors établissement' => $institution = Institution::factory()->create(),
        'site retiré' => $site->update(['publication' => 'retiree', 'retired_at' => now()]),
        'site supprimé' => $site->delete(),
        'établissement supprimé' => $institution->delete(),
        'gestionnaire sans site' => [$role = RoleEcole::GestionnaireDePage, $site = null],
    };

    expect(fn () => accorder($compte, $role, $institution, $site))->toThrow(MandatImpossible::class, $message)
        ->and(SchoolMembership::query()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe(0);
})->with([
    ['hors établissement', 'n’appartient pas'],
    ['site retiré', 'supprimé ou retiré'],
    ['site supprimé', 'supprimé ou retiré'],
    ['établissement supprimé', 'L’établissement est supprimé'],
    ['gestionnaire sans site', 'rattaché à un site'],
]);

it('suspend, rétablit puis retire un mandat en datant chaque changement', function () {
    $mandat = SchoolMembership::factory()->create();

    app(SuspendreMandat::class)->handle($mandat, 'Contrôle des pièces');
    expect($mandat->status)->toBe(StatutMandat::Suspendu)->and($mandat->revoked_at)->toBeNull();

    app(RetablirMandat::class)->handle($mandat);
    expect($mandat->status)->toBe(StatutMandat::Actif);

    app(RetirerMandat::class)->handle($mandat, 'Départ de l\'école');
    expect($mandat->status)->toBe(StatutMandat::Retire)
        ->and($mandat->revoked_at)->not->toBeNull()
        ->and($mandat->fresh()->status)->toBe(StatutMandat::Retire);
});

it('retire directement un mandat suspendu', function () {
    $mandat = SchoolMembership::factory()->suspendu()->create();

    app(RetirerMandat::class)->handle($mandat, 'Abandon de la demande');

    expect($mandat->fresh()->status)->toBe(StatutMandat::Retire);
});

it('exige un motif de 3 à 500 caractères pour suspendre et retirer, pas pour rétablir', function (string $motif) {
    $mandat = SchoolMembership::factory()->create();

    expect(fn () => app(SuspendreMandat::class)->handle($mandat, $motif))->toThrow(MandatImpossible::class, 'motif')
        ->and(fn () => app(RetirerMandat::class)->handle($mandat, $motif))->toThrow(MandatImpossible::class, 'motif')
        ->and($mandat->fresh()->status)->toBe(StatutMandat::Actif)
        ->and(Activity::query()->count())->toBe(0);
})->with([
    'vide' => '',
    'blanc' => '    ',
    'trop court' => 'ok',
    'trop long' => fn () => str_repeat('a', 501),
]);

it('rétablit sans motif', function () {
    $mandat = SchoolMembership::factory()->suspendu()->create();

    expect(app(RetablirMandat::class)->handle($mandat)->status)->toBe(StatutMandat::Actif);
});

it('rejoue chaque geste sans effet ni nouvelle entrée de journal', function () {
    $mandat = SchoolMembership::factory()->create();
    $suspendre = app(SuspendreMandat::class);
    $retablir = app(RetablirMandat::class);
    $retirer = app(RetirerMandat::class);

    $retablir->handle($mandat);
    expect(Activity::query()->count())->toBe(0);

    $suspendre->handle($mandat, 'Première fois');
    $suspendre->handle($mandat, 'Seconde fois');
    expect(Activity::query()->count())->toBe(1);

    $retirer->handle($mandat, 'Départ');
    $date = $mandat->fresh()->revoked_at;
    $this->travel(1)->hours();
    $retirer->handle($mandat, 'Départ encore');

    expect(Activity::query()->count())->toBe(2)
        ->and($mandat->fresh()->revoked_at->equalTo($date))->toBeTrue();
});

it('ne laisse pas un geste lu avant un autre le contredire', function () {
    $mandat = SchoolMembership::factory()->create();
    $perime = SchoolMembership::query()->findOrFail($mandat->id);

    app(RetirerMandat::class)->handle($mandat, 'Départ de l\'école');

    expect(fn () => app(SuspendreMandat::class)->handle($perime, 'Contrôle tardif'))
        ->toThrow(MandatImpossible::class, 'retiré')
        ->and(fn () => app(RetablirMandat::class)->handle($perime))->toThrow(MandatImpossible::class, 'retiré')
        ->and($mandat->fresh()->status)->toBe(StatutMandat::Retire)
        ->and(Activity::query()->count())->toBe(1);
});
