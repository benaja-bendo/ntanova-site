<?php

use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetablirMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

it('journalise chaque geste avec son auteur, son sujet et ses propriétés, sans adresse e-mail', function () {
    $auteur = User::factory()->create();
    $compte = User::factory()->create();
    $site = Campus::factory()->create();

    $mandat = app(AccorderMandat::class)->handle($compte, RoleEcole::GestionnaireDePage, $site->institution, $site, $auteur);
    app(SuspendreMandat::class)->handle($mandat, 'Contrôle des pièces', $auteur);
    app(RetablirMandat::class)->handle($mandat, $auteur);
    app(RetirerMandat::class)->handle($mandat, 'Départ de l\'école', $auteur);

    $entrees = Activity::query()->where('log_name', 'mandats')->orderBy('id')->get();

    expect($entrees->pluck('event')->all())->toBe(['accorde', 'suspendu', 'retabli', 'retire'])
        ->and($entrees->every(fn (Activity $entree) => $entree->subject_id === $mandat->id && $entree->causer_id === $auteur->id))->toBeTrue()
        ->and($entrees->map(fn (Activity $entree) => [
            $entree->properties['ancien_statut'], $entree->properties['nouveau_statut'], $entree->properties['motif'],
        ])->all())->toBe([
            [null, 'actif', null],
            ['actif', 'suspendu', 'Contrôle des pièces'],
            ['suspendu', 'actif', null],
            ['actif', 'retire', 'Départ de l\'école'],
        ])
        ->and($entrees->first()->properties->only(['par', 'beneficiaire', 'role', 'etablissement', 'site'])->all())->toBe([
            'par' => 'compte',
            'beneficiaire' => $compte->id,
            'role' => 'gestionnaire_de_page',
            'etablissement' => $site->institution_id,
            'site' => $site->id,
        ])
        ->and($entrees->toJson())->not->toContain($compte->email)->not->toContain($auteur->email);
});

it('journalise « console » quand aucun compte n\'agit', function () {
    $mandat = app(AccorderMandat::class)->handle(User::factory()->create(), RoleEcole::ResponsableDePage, SchoolMembership::factory()->create()->institution);

    $entree = Activity::query()->where('log_name', 'mandats')->sole();

    expect($entree->causer_id)->toBeNull()
        ->and($entree->properties['par'])->toBe('console')
        ->and($entree->properties['site'])->toBeNull()
        ->and($entree->subject->is($mandat))->toBeTrue();
});

it('n\'écrit rien au journal quand le geste est refusé', function () {
    $mandat = SchoolMembership::factory()->create();

    expect(fn () => app(SuspendreMandat::class)->handle($mandat, ''))->toThrow(Throwable::class)
        ->and(Activity::query()->count())->toBe(0);
});

it('refuse de modifier, de supprimer ou de vider le journal', function () {
    activity('mandats')->causedByAnonymous()->log('mandat accordé');

    refuseParLaBase(fn () => Activity::query()->update(['description' => 'réécrit']));
    refuseParLaBase(fn () => Activity::query()->delete());
    refuseParLaBase(fn () => DB::table('activity_log')->truncate());

    expect(Activity::query()->sole()->description)->toBe('mandat accordé');
});

it('permet la maintenance du journal seulement quand la transaction la déclare', function () {
    activity('mandats')->causedByAnonymous()->log('mandat accordé');

    DB::transaction(function () {
        DB::statement("set local ntanova.maintenance = 'oui'");
        Activity::query()->update(['description' => 'corrigé']);
    });

    expect(Activity::query()->sole()->description)->toBe('corrigé');

    DB::transaction(function () {
        DB::statement("set local ntanova.maintenance = 'oui'");
        Activity::query()->delete();
    });

    expect(Activity::query()->count())->toBe(0);
});

it('refuse toute autre valeur que « oui » pour la maintenance', function () {
    activity('mandats')->causedByAnonymous()->log('mandat accordé');

    DB::statement("set local ntanova.maintenance = 'non'");

    expect(fn () => DB::transaction(fn () => Activity::query()->delete()))->toThrow(QueryException::class);
});
