<?php

use App\Actions\Ecoles\AdapterFonction;
use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Mandats\DeleguerFonction;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function missionConcurrente(): array
{
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id]);
    $agent = User::factory()->create();
    $inviter = fn () => app(DeleguerFonction::class)->handle($direction->user, $direction->id,
        ['email' => $agent->email, 'site' => $site->id, 'fonction' => $fonction->id, 'version' => 1]);

    return compact('site', 'direction', 'fonction', 'agent', 'inviter');
}

it('ne laisse aucun accès quand un retrait croise l’acceptation d’une seconde invitation au même poste', function () {
    ['direction' => $direction, 'agent' => $agent, 'inviter' => $inviter] = missionConcurrente();
    $acces = app(AccepterInvitation::class)->handle($inviter()->id, $agent);
    $seconde = $inviter();

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $seconde->id, 'compte' => $agent->id]],
        ['retirer', ['mandat' => $acces->id, 'auteur' => $direction->user_id]],
    ]);

    expect(array_filter(array_column($resultats, 'sqlstate')))->toBe([], json_encode($resultats))
        ->and($resultats[1]['ok'])->toBeTrue()
        ->and($agent->schoolMemberships()->whereNull('revoked_at')->count())->toBe(0)
        ->and($seconde->refresh()->status)->toBe(StatutInvitation::Annulee);
});

it('ne donne pas une nouvelle version sans relecture quand l’adaptation croise une acceptation', function () {
    ['site' => $site, 'direction' => $direction, 'fonction' => $fonction, 'agent' => $agent, 'inviter' => $inviter] = missionConcurrente();
    $invitation = $inviter();
    $champs = ['geste' => 'apercu', 'nom' => 'Accueil', 'site' => $site->id, 'fonction' => $fonction->id, 'modele' => 'page', 'revision' => 1, 'droits' => ['page.consulter']];
    $champs['preuve'] = app(AdapterFonction::class)->handle($direction->user, $direction->id, $champs)['preuve'];
    $champs['geste'] = 'confirmer';

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $agent->id]],
        ['adapter', ['acteur' => $direction->user_id, 'mandat' => $direction->id, 'champs' => $champs]],
    ]);

    // Une seule des deux décisions aboutit : la nouvelle acceptation impose une relecture, ou la version annule l’invitation.
    expect(array_filter(array_column($resultats, 'sqlstate')))->toBe([], json_encode($resultats))
        ->and(array_filter(array_column($resultats, 'ok')))->toHaveCount(1, json_encode($resultats))
        ->and($agent->schoolMemberships()->count())->toBe($resultats[0]['ok'] ? 1 : 0)
        ->and($fonction->refresh()->revision)->toBe($resultats[1]['ok'] ? 2 : 1);
});
