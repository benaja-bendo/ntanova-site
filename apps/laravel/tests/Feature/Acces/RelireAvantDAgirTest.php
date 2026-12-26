<?php

use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\RelayApplication;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Notification::fake();
    $this->agent = agentInterne('gestionnaire_acces');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

/** Ouvre la page où le geste se relit. */
function pageDeRelecture(string $adresse, array $champs, string $depuis)
{
    $envoi = test()->from($depuis)->post($adresse, $champs)->assertSessionHasNoErrors();
    expect($envoi->headers->get('Location'))->toContain('/admin/acces/relire/');

    return test()->get($envoi->headers->get('Location'))->assertOk();
}

test('donner ou retirer une fonction se relit d’abord : la personne, le rôle et la suite, et quitter ne change rien', function () {
    $personne = User::factory()->create(['name' => 'Alix Ngoma']);
    $url = route('admin.roles.modifier');
    $champs = ['email' => $personne->email, 'role' => 'relecteur'];
    $depuis = route('admin.utilisateurs.voir', $personne);

    pageDeRelecture($url, $champs + ['geste' => 'attribuer'], $depuis)
        ->assertSeeText('Alix Ngoma pourra relire ce que les écoles envoient, sans décider ni publier.')
        ->assertSeeText($personne->email)->assertSeeText('Annuler, ne rien changer')->assertSee('href="'.$depuis.'"', false);
    expect($personne->peutEnInterne('relire'))->toBeFalse();
    $this->assertDatabaseCount('activity_log', 0);

    $this->from($depuis);
    relireEtConfirmer($url, $champs + ['geste' => 'attribuer'])->assertRedirect($depuis)->assertSessionHas('status', 'Alix Ngoma a maintenant la fonction « Relecture ».');
    expect($personne->peutEnInterne('relire'))->toBeTrue();
    pageDeRelecture($url, $champs + ['geste' => 'retirer'], $depuis)
        ->assertSeeText('Alix Ngoma ne pourra plus relire')->assertSeeText('C’est sa seule fonction : cette personne n’entrera plus dans l’administration.');
    expect($personne->peutEnInterne('relire'))->toBeTrue()->and(Activity::query()->where('log_name', 'roles')->count())->toBe(1);
});

test('une confirmation ne sert qu’une fois, ne change pas de cible et n’appartient qu’à son auteur', function () {
    [$bonne, $autre] = User::factory()->count(2)->create();
    $page = pageDeRelecture(route('admin.utilisateurs.dialogue', $bonne), ['geste' => 'bloquer', 'motif' => 'Propos répétés'], route('admin.utilisateurs.voir', $bonne));
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);
    $champs = ['relecture' => $lu[1]];

    // La même clé sur une autre personne, ou par un autre agent : rien.
    $this->post(route('admin.utilisateurs.dialogue', $autre), $champs)->assertSessionHasErrors('relecture');
    $second = agentInterne('gestionnaire_acces');
    $this->actingAs($second)->withSession(preuveDeSecondFacteur($second))->get(route('admin.relire', $lu[1]))->assertRedirect();
    $this->post(route('admin.utilisateurs.dialogue', $bonne), $champs)->assertSessionHasErrors('relecture');
    expect($autre->refresh()->estBloqueDialogue())->toBeFalse()->and($bonne->refresh()->estBloqueDialogue())->toBeFalse();

    // Un champ ajouté à la confirmation ne remplace pas ce qui a été relu.
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))
        ->post(route('admin.utilisateurs.dialogue', $bonne), $champs + ['motif' => 'Autre motif'])->assertSessionHasNoErrors();
    expect($bonne->refresh()->dialogue_blocked_reason)->toBe('Propos répétés');
    $this->post(route('admin.utilisateurs.dialogue', $bonne), $champs)->assertSessionHasErrors('relecture');
    $this->assertDatabaseCount('activity_log', 1);
});

test('ce qui a changé pendant la relecture se relit de nouveau, sans rien écrire', function () {
    $personne = User::factory()->create();
    $url = route('admin.roles.modifier');
    relireEtConfirmer($url, ['email' => $personne->email, 'role' => 'publication', 'geste' => 'attribuer'])->assertSessionHasNoErrors();
    relireEtConfirmer($url, ['email' => $personne->email, 'role' => 'relecteur', 'geste' => 'attribuer'])->assertSessionHasNoErrors();
    $page = pageDeRelecture($url, ['email' => $personne->email, 'role' => 'relecteur', 'geste' => 'retirer'], route('admin.roles'))
        ->assertSeeText('Ses autres fonctions restent : Publication.')->assertDontSeeText('sa seule fonction');
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);
    // Un autre membre de l'équipe retire l'autre fonction : la conséquence n'est plus celle qui a été lue.
    $personne->removeRole('publication');

    $retour = $this->post($url, ['relecture' => $lu[1]]);
    expect($personne->peutEnInterne('relire'))->toBeTrue();
    $this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('Ça a changé depuis ta dernière lecture.')->assertSeeText('C’est sa seule fonction');
});

test('modifier rend la saisie, et rien ne s’écrit', function () {
    $compte = agentInterne('relais');
    $demande = RelayApplication::factory()->for($compte)->create(['status' => 'acceptee', 'decided_by' => $this->agent->id, 'decided_at' => now()]);
    $depuis = route('admin.relais.voir', $compte);
    $page = pageDeRelecture(route('admin.relais.traiter', $demande), ['formulaire' => 'collecte', 'revision' => 1, 'geste' => 'suspendre', 'message' => 'Téléphone à vérifier'], $depuis)
        ->assertSeeText($compte->name.' ne pourra plus relever d’école, tout de suite.')->assertSeeText('La personne lira : « Téléphone à vérifier »');
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);

    $this->post(route('admin.relais.traiter', $demande), ['relecture' => $lu[1], 'modifier' => '1'])->assertRedirect($depuis);
    $this->get($depuis)->assertOk()->assertSee('Téléphone à vérifier</textarea>', false);
    expect($compte->estRelais())->toBeTrue()->and($demande->refresh()->status)->toBe('acceptee');
});

test('annuler l’invitation d’un remplaçant prévient que la direction en poste s’en va quand même', function () {
    $sortant = SchoolMembership::factory()->create();
    $effet = now()->addDays(5)->startOfMinute();
    $sortant->forceFill(['ends_at' => $effet])->save();
    $invitation = SchoolInvitation::factory()->directeurEtablissement($sortant->institution)->create();
    $invitation->forceFill(['predecessor_id' => $sortant->id, 'takes_office_at' => $effet])->save();

    pageDeRelecture(route('admin.invitations.annuler', $invitation), ['motif' => 'Mauvaise adresse'], route('admin.invitations.index'))
        ->assertSeeText($sortant->user->name.' perdra quand même la direction')->assertSeeText('plus personne ne dirigera ce lieu');
    expect($invitation->refresh()->status)->toBe(StatutInvitation::EnAttente);
});

test('une invitation refusée ne passe pas par la relecture et n’envoie aucun courrier avant la confirmation', function () {
    $site = Campus::factory()->publiee()->create();
    $champs = ['email' => 'nouveau@example.test', 'institution_id' => $site->institution_id, 'campus_id' => $site->id, 'role' => 'gestionnaire_de_page',
        'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Appel fictif'];
    pageDeRelecture(route('admin.invitations.store'), $champs, route('admin.invitations.index'))
        ->assertSeeText('Gestionnaire de page')->assertSeeText($site->institution->name)->assertSeeText('nouveau@example.test');
    Notification::assertNothingSent();
    $this->assertDatabaseCount('school_invitations', 0);
    SchoolMembership::factory()->directeurDuSite($site)->create();
    $this->from(route('admin.invitations.index'))->post(route('admin.invitations.store'), $champs)->assertRedirect(route('admin.invitations.index'))->assertSessionHasErrors('invitation');
});
