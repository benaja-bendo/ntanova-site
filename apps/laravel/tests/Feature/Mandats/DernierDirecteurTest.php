<?php

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;

/**
 * Question ouverte côté fondateur : que faire quand on retire le dernier directeur d'une école ?
 * Ces tests ne tranchent pas : ils fixent ce que le code fait aujourd'hui, pour qu'un changement soit voulu.
 */
function ecoleAvecUnSeulDirecteur(): array
{
    $site = Campus::factory()->publiee()->create();
    $directeur = User::factory()->create();
    $mandat = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($directeur)->create();
    $gestionnaire = SchoolMembership::factory()->gestionnaire($site)->create();

    return compact('site', 'directeur', 'mandat', 'gestionnaire');
}

it('comportement actuel, à décider : le retrait du dernier directeur d\'une école n\'est pas refusé et laisse l\'école sans directeur', function () {
    ['site' => $site, 'mandat' => $mandat, 'gestionnaire' => $gestionnaire] = ecoleAvecUnSeulDirecteur();

    $retire = app(RetirerMandat::class)->handle($mandat, 'Départ de la direction.', compteAdministrateur());

    expect($retire->status)->toBe(StatutMandat::Retire)
        ->and(SchoolMembership::query()->open()->directingInstitution($site->institution)->count())->toBe(0, 'L\'école n\'a plus aucun directeur.')
        ->and($gestionnaire->fresh()->status)->toBe(StatutMandat::Actif, 'Les gestionnaires de page gardent leur mandat.');
});

it('comportement actuel, à décider : les invitations en attente du dernier directeur retiré sont refusées et annulées à l\'acceptation', function () {
    ['site' => $site, 'directeur' => $directeur, 'mandat' => $mandat] = ecoleAvecUnSeulDirecteur();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    app(RetirerMandat::class)->handle($mandat, 'Départ de la direction.', compteAdministrateur());

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente, 'Le retrait ne touche pas aux invitations déjà faites.')
        ->and(fn () => app(AccepterInvitation::class)->handle($invitation->id, $compte))->toThrow(InvitationImpossible::class)
        ->and($invitation->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();
});

it('comportement actuel, à décider : l\'administration peut toujours inviter dans une école sans directeur', function () {
    ['site' => $site, 'mandat' => $mandat] = ecoleAvecUnSeulDirecteur();
    $administrateur = compteAdministrateur();
    app(RetirerMandat::class)->handle($mandat, 'Départ de la direction.', $administrateur);

    $invitation = app(InviterDansUneEcole::class)->handle($administrateur, 'nouvelle.direction@exemple.test', RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');

    expect($invitation->status)->toBe(StatutInvitation::EnAttente);
});
