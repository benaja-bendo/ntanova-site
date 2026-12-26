<?php

use App\Actions\Acces\ConsequencesCompte;
use App\Enums\Role;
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

test('donner et retirer chaque fonction ont chacun leur phrase, sans promettre un geste gardé par ailleurs', function (string $role, string $donner, string $retirer) {
    $personne = User::factory()->create(['name' => 'Alix Ngoma']);
    $phrase = fn (bool $ajout): string => app(ConsequencesCompte::class)->fonction($personne, Role::from($role), $ajout)->phrase;
    expect($phrase(true))->toBe('Alix Ngoma pourra '.$donner.'.');
    $personne->assignRole(Role::from($role)->preparer());
    expect($phrase(false))->toBe('Alix Ngoma ne pourra plus '.$retirer.'.');
})->with([
    ['fondateur', 'tout faire dans l’administration', 'relire ce que les écoles envoient, décider de ce qui est accepté, mettre en ligne ce qui a été accepté, donner ou retirer des accès, aider les personnes qui n’arrivent pas à entrer ni publier pour une école sans compte'],
    ['administrateur', 'relire, décider, publier, gérer les accès et aider', 'relire ce que les écoles envoient, décider de ce qui est accepté, mettre en ligne ce qui a été accepté, donner ou retirer des accès ni aider les personnes qui n’arrivent pas à entrer'],
    ['relais', 'relever des écoles sur le terrain', 'relever d’école sur le terrain'],
    ['relecteur', 'relire ce que les écoles envoient, sans décider ni publier', 'relire ce que les écoles envoient'],
    ['decideur', 'relire et décider de ce que les écoles et les relais envoient, sans publier', 'relire ce que les écoles envoient ni décider de ce qui est accepté'],
    ['publication', 'mettre en ligne ce qui a été accepté, sans décider', 'mettre en ligne ce qui a été accepté'],
    ['gestionnaire_acces', 'donner et retirer des accès', 'donner ou retirer des accès'],
    ['assistance', 'aider les personnes qui n’arrivent pas à entrer, sans donner d’accès', 'aider les personnes qui n’arrivent pas à entrer'],
]);

test('retirer une fonction ne dit perdu que ce qui l’est vraiment', function () {
    $personne = User::factory()->create(['name' => 'Alix Ngoma']);
    $personne->assignRole(Role::Relecteur->preparer(), Role::Decideur->preparer());
    $phrase = fn (Role $role): string => app(ConsequencesCompte::class)->fonction($personne, $role, false)->phrase;
    expect($phrase(Role::Decideur))->toBe('Alix Ngoma ne pourra plus décider de ce qui est accepté.')
        ->and($phrase(Role::Relecteur))->toBe('Alix Ngoma perdra cette fonction, mais ses autres fonctions lui laissent les mêmes gestes.');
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

    $this->post(route('admin.relais.traiter', $demande), ['relecture' => $lu[1], 'modifier' => '1'])->assertRedirect($depuis.'#saisie');
    $this->get($depuis)->assertOk()->assertSee('id="saisie"', false)->assertSee('Téléphone à vérifier</textarea>', false);
    expect($compte->estRelais())->toBeTrue()->and($demande->refresh()->status)->toBe('acceptee');
});

test('annuler l’invitation d’un remplaçant dit que la direction en poste garde sa place, et le fait', function () {
    $sortant = SchoolMembership::factory()->create();
    $effet = now()->addDays(5)->startOfMinute();
    $sortant->forceFill(['ends_at' => $effet])->save();
    $invitation = SchoolInvitation::factory()->directeurEtablissement($sortant->institution)->create();
    $invitation->forceFill(['predecessor_id' => $sortant->id, 'takes_office_at' => $effet])->save();
    $envoi = [route('admin.invitations.annuler', $invitation), ['motif' => 'Mauvaise adresse']];

    pageDeRelecture(...[...$envoi, route('admin.invitations.index')])
        ->assertSeeText($sortant->user->name.' garde la direction')->assertDontSeeText('perdra quand même')
        // Deux boutons qui commencent par « annuler » se confondaient.
        ->assertSeeText('Confirmer l’annulation')->assertSeeText('Garder l’invitation')->assertDontSeeText('Annuler, ne rien changer');
    expect($invitation->refresh()->status)->toBe(StatutInvitation::EnAttente)->and($sortant->refresh()->ends_at)->not->toBeNull();
    relireEtConfirmer(...$envoi)->assertSessionHasNoErrors();
    expect($invitation->refresh()->status)->toBe(StatutInvitation::Annulee)->and($sortant->refresh()->ends_at)->toBeNull();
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
