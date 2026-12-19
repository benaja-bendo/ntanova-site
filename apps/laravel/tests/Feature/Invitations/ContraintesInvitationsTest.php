<?php

use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('crée une invitation avec ses relations, ses défauts et un identifiant UUID', function () {
    $site = Campus::factory()->create();

    $invitation = SchoolInvitation::factory()->gestionnaire($site)->create()->refresh();

    expect($invitation->id)->toBeUuid()
        ->and($invitation->status)->toBe(StatutInvitation::EnAttente)
        ->and($invitation->role)->toBe(RoleEcole::GestionnaireDePage)
        ->and($invitation->campus->is($site))->toBeTrue()
        ->and($invitation->institution->is($site->institution))->toBeTrue()
        ->and($invitation->invitedBy)->toBeInstanceOf(User::class);
});

it('accepte un directeur de tout l\'établissement, vérifié', function () {
    expect(SchoolInvitation::factory()->directeurEtablissement()->create()->campus_id)->toBeNull();
});

it('refuse en base un directeur sans canal, sans date ou sans note de vérification', function (array $manque) {
    refuseParLaBase(fn () => SchoolInvitation::factory()->directeurEtablissement()->create($manque));
})->with([
    'sans canal' => [['verification_channel' => null]],
    'sans date' => [['verified_on' => null]],
    'sans note' => [['verification_note' => null]],
    'note vide' => [['verification_note' => '  ']],
]);

it('refuse en base un gestionnaire sans site', function () {
    refuseParLaBase(fn () => SchoolInvitation::factory()->create(['role' => RoleEcole::GestionnaireDePage, 'campus_id' => null]));
});

it('refuse en base un site qui n\'appartient pas à l\'établissement de l\'invitation', function () {
    $site = Campus::factory()->create();

    refuseParLaBase(fn () => SchoolInvitation::factory()->create([
        'role' => RoleEcole::GestionnaireDePage,
        'institution_id' => Institution::factory()->create()->id,
        'campus_id' => $site->id,
    ]));
});

it('refuse en base une adresse qui n\'est pas en minuscules ou qui garde des espaces', function (string $adresse) {
    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire()->create(['email' => $adresse]));
})->with(['Marie@Example.test', ' marie@example.test', 'marie@example.test ', '']);

it('refuse en base une adresse de plus de 254 signes et une note de plus de 300', function () {
    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire()->create(['email' => str_repeat('a', 250).'@example.test']));
    refuseParLaBase(fn () => SchoolInvitation::factory()->directeurEtablissement()->create(['verification_note' => str_repeat('a', 301)]));
});

it('refuse en base un rôle, un statut ou un canal hors des listes fermées', function (string $colonne, string $valeur) {
    refuseParLaBase(function () use ($colonne, $valeur) {
        $invitation = SchoolInvitation::factory()->directeurEtablissement()->create();
        DB::table('school_invitations')->where('id', $invitation->id)->update([$colonne => $valeur]);
    });
})->with([
    'rôle' => ['role', 'administrateur'],
    'statut' => ['status', 'refusee'],
    'canal' => ['verification_channel', 'telepathie'],
]);

it('refuse en base un statut qui ne correspond pas à ses dates', function (array $etat) {
    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire()->create($etat));
})->with([
    'acceptée sans date, sans compte ni mandat' => [['status' => StatutInvitation::Acceptee]],
    'annulée sans date d\'annulation' => [['status' => StatutInvitation::Annulee]],
    'en attente avec une date d\'annulation' => [['cancelled_at' => '2026-12-01 10:00:00']],
    'en attente avec une date d\'acceptation' => [['accepted_at' => '2026-12-01 10:00:00']],
]);

it('refuse en base une invitation acceptée à laquelle il manque le compte ou le mandat', function () {
    $compte = User::factory()->create();
    $site = Campus::factory()->create();
    $mandat = SchoolMembership::factory()->gestionnaire($site)->create(['user_id' => $compte->id]);

    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire($site)->create(['status' => StatutInvitation::Acceptee, 'accepted_at' => now(), 'accepted_by' => $compte->id]));
    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire($site)->create(['status' => StatutInvitation::Acceptee, 'accepted_at' => now(), 'membership_id' => $mandat->id]));

    expect(SchoolInvitation::factory()->gestionnaire($site)->create([
        'status' => StatutInvitation::Acceptee, 'accepted_at' => now(), 'accepted_by' => $compte->id, 'membership_id' => $mandat->id,
    ])->status)->toBe(StatutInvitation::Acceptee);
});

it('refuse en base une seconde invitation en attente pour la même adresse, le même lieu et le même rôle', function () {
    $site = Campus::factory()->create();
    SchoolInvitation::factory()->gestionnaire($site)->create(['email' => 'marie@example.test']);

    refuseParLaBase(fn () => SchoolInvitation::factory()->gestionnaire($site)->create(['email' => 'marie@example.test']));
});

it('traite un site nul comme un lieu à part entière : un seul directeur d\'établissement en attente par adresse', function () {
    $etablissement = Institution::factory()->create();
    SchoolInvitation::factory()->directeurEtablissement($etablissement)->create(['email' => 'marie@example.test']);

    refuseParLaBase(fn () => SchoolInvitation::factory()->directeurEtablissement($etablissement)->create(['email' => 'marie@example.test']));
});

it('accepte une nouvelle invitation en attente quand la précédente est close, ou pour un autre site ou un autre rôle', function () {
    $site = Campus::factory()->create();
    $autreSite = Campus::factory()->for($site->institution)->create();
    SchoolInvitation::factory()->gestionnaire($site)->annulee()->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire($site)->expiree()->create(['email' => 'marie@example.test']);

    SchoolInvitation::factory()->gestionnaire($site)->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire($autreSite)->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->directeurDuSite($site)->create(['email' => 'marie@example.test']);

    expect(SchoolInvitation::query()->count())->toBe(5);
});

it('protège l\'établissement, le site et le compte invitant contre une suppression qui orphelinerait l\'invitation', function () {
    $invitation = SchoolInvitation::factory()->gestionnaire()->create();

    refuseParLaBase(fn () => DB::table('campuses')->where('id', $invitation->campus_id)->delete());
    refuseParLaBase(fn () => DB::table('institutions')->where('id', $invitation->institution_id)->delete());
    refuseParLaBase(fn () => DB::table('users')->where('id', $invitation->invited_by)->delete());
});
