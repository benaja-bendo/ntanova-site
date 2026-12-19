<?php

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('crée un mandat avec un UUID, ses relations et un défaut « actif »', function () {
    $auteur = User::factory()->create();
    $campus = Campus::factory()->create();

    $mandat = SchoolMembership::factory()->gestionnaire($campus)->create(['granted_by' => $auteur->id])->refresh();

    expect(Str::isUuid($mandat->id))->toBeTrue()
        ->and($mandat->status)->toBe(StatutMandat::Actif)
        ->and($mandat->role)->toBe(RoleEcole::GestionnaireDePage)
        ->and($mandat->campus->is($campus))->toBeTrue()
        ->and($mandat->institution->is($campus->institution))->toBeTrue()
        ->and($mandat->grantedBy->is($auteur))->toBeTrue()
        ->and($mandat->user->schoolMemberships)->toHaveCount(1)
        ->and($campus->memberships)->toHaveCount(1)
        ->and($campus->institution->memberships)->toHaveCount(1);
});

it('accepte un directeur sans site (tout l\'établissement)', function () {
    $mandat = SchoolMembership::factory()->directeurEtablissement()->create();

    expect($mandat->campus_id)->toBeNull();
});

it('refuse en base un gestionnaire sans site', function () {
    refuseParLaBase(fn () => SchoolMembership::factory()->create([
        'role' => RoleEcole::GestionnaireDePage,
        'campus_id' => null,
    ]));
});

it('refuse en base un site qui n\'appartient pas à l\'établissement du mandat', function () {
    $campus = Campus::factory()->create();
    $autre = Institution::factory()->create();

    refuseParLaBase(fn () => SchoolMembership::factory()->create([
        'institution_id' => $autre->id,
        'campus_id' => $campus->id,
    ]));
});

it('refuse en base un rôle ou un statut inconnu', function (string $colonne, string $valeur) {
    refuseParLaBase(fn () => DB::table('school_memberships')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => User::factory()->create()->id,
        'institution_id' => Institution::factory()->create()->id,
        'role' => RoleEcole::Directeur->value,
        'status' => 'actif',
        $colonne => $valeur,
    ]));
})->with([
    'rôle' => ['role', 'proviseur'],
    'statut' => ['status', 'archive'],
]);

it('lie « retiré » et la date de retrait dans les deux sens', function () {
    refuseParLaBase(fn () => SchoolMembership::factory()->create([
        'status' => StatutMandat::Retire,
        'revoked_at' => null,
    ]));
    refuseParLaBase(fn () => SchoolMembership::factory()->create([
        'status' => StatutMandat::Actif,
        'revoked_at' => now(),
    ]));

    expect(SchoolMembership::factory()->retire()->create()->revoked_at)->not->toBeNull();
});

it('refuse un second mandat ouvert identique, portée établissement comprise, et le rouvre après un retrait', function () {
    $compte = User::factory()->create();
    $institution = Institution::factory()->create();
    $campus = Campus::factory()->for($institution)->create();

    $parametres = fn (?Campus $site) => [
        'user_id' => $compte->id,
        'institution_id' => $institution->id,
        'campus_id' => $site?->id,
        'role' => RoleEcole::Directeur,
    ];

    $etablissement = SchoolMembership::factory()->create($parametres(null));
    SchoolMembership::factory()->create($parametres($campus));

    refuseParLaBase(fn () => SchoolMembership::factory()->create($parametres(null)));
    refuseParLaBase(fn () => SchoolMembership::factory()->suspendu()->create($parametres($campus)));

    $etablissement->update(['status' => StatutMandat::Retire, 'revoked_at' => now()]);

    expect(SchoolMembership::factory()->create($parametres(null))->exists)->toBeTrue()
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->count())->toBe(3);
});

it('refuse de changer l\'établissement d\'un site qui a des mandats, et l\'autorise sinon', function () {
    $campus = Campus::factory()->create();
    $libre = Campus::factory()->create();
    $autre = Institution::factory()->create();
    SchoolMembership::factory()->gestionnaire($campus)->retire()->create();

    refuseParLaBase(fn () => $campus->update(['institution_id' => $autre->id]));

    expect($campus->fresh()->institution_id)->not->toBe($autre->id)
        ->and($libre->update(['institution_id' => $autre->id]))->toBeTrue();
});

it('refuse de supprimer pour de bon un compte, un établissement ou un site qui ont des mandats', function () {
    $mandat = SchoolMembership::factory()->gestionnaire()->create();

    refuseParLaBase(fn () => DB::table('users')->where('id', $mandat->user_id)->delete());
    refuseParLaBase(fn () => DB::table('campuses')->where('id', $mandat->campus_id)->delete());
    refuseParLaBase(fn () => DB::table('institutions')->where('id', $mandat->institution_id)->delete());
});

it('ne retient comme actifs que les mandats actifs avec open()', function () {
    $actif = SchoolMembership::factory()->create();
    SchoolMembership::factory()->suspendu()->create();
    SchoolMembership::factory()->retire()->create();

    expect(SchoolMembership::query()->open()->pluck('id')->all())->toBe([$actif->id]);
});
