<?php

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RefuserInvitation;
use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Enums\CanalVerification;
use App\Enums\Publication;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Une invitation en attente d'un gestionnaire de page, faite par un administrateur, et le compte à son adresse (confirmée).
 *
 * @return array{invitation: SchoolInvitation, compte: User, site: Campus, invitant: User}
 */
function invitationEtCompte(): array
{
    $invitant = compteAdministrateur();
    $site = Campus::factory()->publiee()->create();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($invitant)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    return compact('invitation', 'compte', 'site', 'invitant');
}

function accepter(SchoolInvitation|string $invitation, User $compte): SchoolMembership
{
    return app(AccepterInvitation::class)->handle($invitation instanceof SchoolInvitation ? $invitation->id : $invitation, $compte);
}

it('ouvre le mandat à la bonne adresse confirmée, accordé par l\'invitant, et lie l\'invitation', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site, 'invitant' => $invitant] = invitationEtCompte();

    $mandat = accepter($invitation, $compte);
    $invitation->refresh();

    expect($mandat->user_id)->toBe($compte->id)
        ->and($mandat->role)->toBe(RoleEcole::GestionnaireDePage)
        ->and($mandat->status)->toBe(StatutMandat::Actif)
        ->and($mandat->campus_id)->toBe($site->id)
        ->and($mandat->institution_id)->toBe($site->institution_id)
        ->and($mandat->granted_by)->toBe($invitant->id)
        ->and($invitation->status)->toBe(StatutInvitation::Acceptee)
        ->and($invitation->accepted_by)->toBe($compte->id)
        ->and($invitation->accepted_at)->not->toBeNull()
        ->and($invitation->membership_id)->toBe($mandat->id)
        ->and($compte->can('propose', $site))->toBeTrue();

    $entree = Activity::query()->where('log_name', 'invitations')->where('event', 'accepte')->sole();
    expect($entree->causer_id)->toBe($compte->id)
        ->and($entree->subject_id)->toBe($invitation->id)
        ->and($entree->properties['mandat'])->toBe($mandat->id)
        ->and($entree->toJson())->not->toContain($compte->email);
});

it('compare les adresses sans tenir compte de la casse', function () {
    ['invitation' => $invitation, 'site' => $site] = invitationEtCompte();
    $compte = User::factory()->create(['email' => strtoupper($invitation->email)]);

    expect(accepter($invitation, $compte)->campus_id)->toBe($site->id);
});

it('ouvre un directeur de tout l\'établissement quand l\'invitation n\'a pas de site', function () {
    $invitation = SchoolInvitation::factory()->directeurEtablissement()->parUnDirecteur(compteAdministrateur())->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    $mandat = accepter($invitation, $compte);

    expect($mandat->role)->toBe(RoleEcole::Directeur)
        ->and($mandat->campus_id)->toBeNull()
        ->and($compte->can('view', $invitation->institution))->toBeTrue();
});

it('refuse un compte dont l\'adresse n\'est pas confirmée, sans toucher l\'invitation', function () {
    ['invitation' => $invitation] = invitationEtCompte();
    $nonConfirme = User::factory()->unverified()->create(['email' => 'autre@example.test']);
    $invitation->update(['email' => 'autre@example.test']);

    expect(fn () => accepter($invitation, $nonConfirme))->toThrow(InvitationImpossible::class, InvitationImpossible::adresseNonConfirmee()->getMessage());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente)
        ->and(SchoolMembership::query()->where('user_id', $nonConfirme->id)->exists())->toBeFalse();
});

it('relit l\'adresse du compte en base : une adresse déconfirmée depuis le chargement ne passe pas', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();
    User::query()->whereKey($compte->id)->update(['email_verified_at' => null]);

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::adresseNonConfirmee()->getMessage());
});

it('répond « introuvable » de la même façon à un autre compte, à un identifiant inconnu et à un identifiant mal formé', function (string $cas) {
    ['invitation' => $invitation] = invitationEtCompte();
    $autre = User::factory()->create();
    $identifiant = match ($cas) {
        'autre compte' => $invitation->id,
        'identifiant inconnu' => (string) Str::uuid(),
        'identifiant mal formé' => 'pas-un-uuid',
    };

    foreach ([fn () => accepter($identifiant, $autre), fn () => app(RefuserInvitation::class)->handle($identifiant, $autre)] as $geste) {
        try {
            $geste();
            $this->fail('Le geste aurait dû être refusé.');
        } catch (InvitationImpossible $refus) {
            expect($refus->estIntrouvable())->toBeTrue()
                ->and($refus->getMessage())->toBe(InvitationImpossible::introuvable()->getMessage());
        }
    }

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente);
})->with(['autre compte', 'identifiant inconnu', 'identifiant mal formé']);

it('marque « expirée » l\'invitation échue qu\'on tente d\'accepter, et refuse', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();
    $invitation->update(['expires_at' => now()->subSecond()]);

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::expiree()->getMessage());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Expiree)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();
});

it('refuse une invitation annulée ou déjà marquée expirée', function (array $etat, string $message) {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();
    $invitation->update($etat);

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, $message)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();
})->with([
    'annulée' => [['status' => StatutInvitation::Annulee, 'cancelled_at' => '2026-12-01 10:00:00'], 'annulée'],
    'expirée' => [['status' => StatutInvitation::Expiree], 'expiré'],
]);

it('rejoue l\'acceptation sans doublon : même mandat, une seule ligne de journal', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();

    $premier = accepter($invitation, $compte);
    $second = accepter($invitation, $compte);

    expect($second->id)->toBe($premier->id)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->count())->toBe(1)
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'accepte')->count())->toBe(1)
        ->and(Activity::query()->where('log_name', 'mandats')->where('event', 'accorde')->count())->toBe(1);
});

it('reprend le mandat identique déjà ouvert sans en créer un second', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationEtCompte();
    $existant = app(AccorderMandat::class)->handle($compte, RoleEcole::GestionnaireDePage, $site->institution, $site);

    $mandat = accepter($invitation, $compte);

    expect($mandat->id)->toBe($existant->id)
        ->and($invitation->fresh()->membership_id)->toBe($existant->id)
        ->and($invitation->fresh()->status)->toBe(StatutInvitation::Acceptee)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->count())->toBe(1);
});

it('laisse l\'invitation en attente quand un mandat identique existe mais est suspendu', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationEtCompte();
    $existant = app(AccorderMandat::class)->handle($compte, RoleEcole::GestionnaireDePage, $site->institution, $site);
    app(SuspendreMandat::class)->handle($existant, 'Contrôle en cours');

    expect(fn () => accepter($invitation, $compte))->toThrow(MandatImpossible::class, MandatImpossible::dejaSuspendu()->getMessage());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente);
});

it('annule l\'invitation quand l\'invitant a perdu son droit', function (string $perte) {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationEtCompte();
    $invitant = User::factory()->create();
    $mandatDirecteur = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($invitant)->create();
    $invitation->update(['invited_by' => $invitant->id]);

    match ($perte) {
        'mandat suspendu' => app(SuspendreMandat::class)->handle($mandatDirecteur, 'Départ en congé'),
        'mandat retiré' => app(RetirerMandat::class)->handle($mandatDirecteur, 'Fin de fonction'),
        'directeur limité à un autre site' => $mandatDirecteur->update(['campus_id' => Campus::factory()->publiee()->for($site->institution)->create()->id]),
    };

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::invitantSansDroit()->getMessage());

    $annulee = $invitation->fresh();
    expect($annulee->status)->toBe(StatutInvitation::Annulee)
        ->and($annulee->cancelled_by)->toBeNull()
        ->and($annulee->cancelled_at)->not->toBeNull()
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'annule')->sole()->properties['par'])->toBe('systeme');
})->with(['mandat suspendu', 'mandat retiré', 'directeur limité à un autre site']);

it('annule l\'invitation d\'un administrateur qui a perdu son rôle', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'invitant' => $invitant] = invitationEtCompte();
    $invitant->removeRole(Role::Administrateur);

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::invitantSansDroit()->getMessage());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Annulee);
});

it('annule l\'invitation dont le site ou l\'établissement n\'est plus disponible', function (string $changement) {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationEtCompte();

    match ($changement) {
        'site retiré' => $site->update(['publication' => Publication::Retiree, 'retired_at' => now()]),
        'site supprimé' => $site->delete(),
        'établissement supprimé' => $site->institution->delete(),
        'site changé d\'établissement' => (function () use ($site) {
            // La clé composite refuse ce déplacement tant que l'invitation existe : on la lève le temps du test.
            DB::statement('alter table school_invitations drop constraint school_invitations_campus_institution_foreign');
            $site->update(['institution_id' => Institution::factory()->create()->id]);
        })(),
    };

    expect(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::lieuInactif()->getMessage());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();
})->with(['site retiré', 'site supprimé', 'établissement supprimé', 'site changé d\'établissement']);

it('refuse en base de déplacer un site vers un autre établissement tant qu\'une invitation le vise', function () {
    ['site' => $site] = invitationEtCompte();

    refuseParLaBase(fn () => $site->update(['institution_id' => Institution::factory()->create()->id]));
});

it('ne laisse pas un homonyme de casse reprendre une invitation déjà acceptée par un autre compte', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();
    accepter($invitation, $compte);
    $homonyme = User::factory()->create(['email' => strtoupper($compte->email)]);

    expect(fn () => accepter($invitation, $homonyme))->toThrow(InvitationImpossible::class, InvitationImpossible::dejaAcceptee()->getMessage());
});

it('refuse une invitation : close comme annulée par le destinataire, rejouable, sans mandat', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationEtCompte();

    app(RefuserInvitation::class)->handle($invitation->id, $compte);
    app(RefuserInvitation::class)->handle($invitation->id, $compte);
    $refusee = $invitation->fresh();

    expect($refusee->status)->toBe(StatutInvitation::Annulee)
        ->and($refusee->cancelled_by)->toBe($compte->id)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'refuse')->count())->toBe(1)
        ->and(fn () => accepter($invitation, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::annulee()->getMessage());
});

it('ne laisse pas refuser une invitation acceptée, annulée par un autre ou échue, ni avec une adresse non confirmée', function () {
    ['invitation' => $acceptee, 'compte' => $compte] = invitationEtCompte();
    accepter($acceptee, $compte);
    ['invitation' => $annulee, 'compte' => $destinataire, 'invitant' => $invitant] = invitationEtCompte();
    app(AnnulerInvitation::class)->handle($annulee, 'Plus nécessaire', $invitant);
    ['invitation' => $echue, 'compte' => $destinataireEchue] = invitationEtCompte();
    $echue->update(['expires_at' => now()->subMinute()]);
    ['invitation' => $autre] = invitationEtCompte();
    $nonConfirme = User::factory()->unverified()->create(['email' => 'nonconfirme@example.test']);
    $autre->update(['email' => $nonConfirme->email]);

    expect(fn () => app(RefuserInvitation::class)->handle($acceptee->id, $compte))->toThrow(InvitationImpossible::class, InvitationImpossible::dejaAcceptee()->getMessage())
        ->and(fn () => app(RefuserInvitation::class)->handle($annulee->id, $destinataire))->toThrow(InvitationImpossible::class, InvitationImpossible::annulee()->getMessage())
        ->and(fn () => app(RefuserInvitation::class)->handle($echue->id, $destinataireEchue))->toThrow(InvitationImpossible::class, InvitationImpossible::expiree()->getMessage())
        ->and(fn () => app(RefuserInvitation::class)->handle($autre->id, $nonConfirme))->toThrow(InvitationImpossible::class, InvitationImpossible::adresseNonConfirmee()->getMessage());

    expect($acceptee->fresh()->status)->toBe(StatutInvitation::Acceptee)
        ->and($echue->fresh()->status)->toBe(StatutInvitation::Expiree)
        ->and($autre->fresh()->status)->toBe(StatutInvitation::EnAttente);
});

it('mène un directeur invité par l\'administration jusqu\'à l\'invitation de son gestionnaire, qui reçoit le droit du seul site', function () {
    Notification::fake();
    $administrateur = compteAdministrateur();
    $site = Campus::factory()->publiee()->create();
    $voisin = Campus::factory()->publiee()->for($site->institution)->create();
    $directeur = User::factory()->create(['email' => 'directeur@example.test']);
    $gestionnaire = User::factory()->create(['email' => 'gestionnaire@example.test']);

    $invitationDirecteur = app(InviterDansUneEcole::class)->handle($administrateur, 'directeur@example.test', RoleEcole::Directeur, $site->institution, null, CanalVerification::Appel, '2026-12-01', 'Appel au secrétariat.');
    accepter($invitationDirecteur, $directeur);
    $invitationGestionnaire = app(InviterDansUneEcole::class)->handle($directeur, 'gestionnaire@example.test', RoleEcole::GestionnaireDePage, $site->institution, $site);
    $mandat = accepter($invitationGestionnaire, $gestionnaire);

    expect($mandat->granted_by)->toBe($directeur->id)
        ->and($gestionnaire->can('propose', $site))->toBeTrue()
        ->and($gestionnaire->can('propose', $voisin))->toBeFalse()
        ->and($gestionnaire->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, $site]))->toBeFalse();
});
