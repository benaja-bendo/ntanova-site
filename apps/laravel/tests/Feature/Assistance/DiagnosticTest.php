<?php

use App\Enums\RoleEcole;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Spatie\Activitylog\Models\Activity;

test('un compte en attente ne fournit aucun prétexte pour parcourir les invitations ou un dossier', function () {
    $compte = User::factory()->unverified()->create();
    SchoolInvitation::factory()->gestionnaire()->create(['email' => $compte->email]);
    $this->actingAs($compte)->get(route('aide.index'))->assertOk()->assertDontSee('Fonction concernée');
    $this->post(route('aide.ouvrir'), ['motif' => 'depart', 'accord' => 1])->assertForbidden();
    $this->post(route('aide.ouvrir'), ['motif' => 'compte', 'accord' => 1])->assertSessionHasNoErrors();
    $item = AccessCase::sole();
    $agent = agentInterne('assistance');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('aide.assistance.consulter', $item))
        ->assertOk()->assertSee('Son adresse e-mail n’est pas encore confirmée')->assertDontSee($compte->email);
    $this->get(route('admin.invitations.index'))->assertForbidden();
    $this->get(route('aide.acces.index'))->assertForbidden();
});

test('la perte du téléphone du relais donne un diagnostic minimal et une transmission sans modifier le compte', function () {
    $personne = agentInterne('relais');
    $mandat = SchoolMembership::factory()->directeurDuSite(Campus::factory()->create(['label' => 'Lieu privé']))->for($personne)->create();
    $this->actingAs($personne)->get(route('aide.index'))->assertSee('À régler d’abord : 1 accès dans une école, 0 rôle de promoteur.');
    foreach ([1, 2] as $i) {
        $this->post(route('aide.ouvrir'), ['motif' => 'telephone', 'accord' => 1, 'mandat' => $mandat->id])->assertRedirect();
    }
    $item = AccessCase::sole();
    expect($item->campus_id)->toBeNull()->and($item->membership_id)->toBeNull();
    $url = route('aide.assistance.consulter', $item);
    $this->get($url)->assertForbidden();
    $agent = agentInterne('assistance');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('aide.assistance.index'))->assertOk()->assertSee($url);
    $this->get($url)->assertOk()->assertSee('Cette personne est relais.')->assertDontSee($personne->email)->assertDontSee('Lieu privé')->assertDontSee($mandat->id);
    $this->get(route('ecole.espace', $mandat))->assertNotFound();
    $this->post($url, ['revision' => 1, 'geste' => 'acces'])->assertRedirect();
    $this->get($url)->assertNotFound();
    $responsable = agentInterne('gestionnaire_acces');
    $this->actingAs($responsable)->withSession(preuveDeSecondFacteur($responsable))->post(route('aide.acces.traiter', $item), ['revision' => 2, 'geste' => 'repondre', 'reponse' => 'recuperation'])->assertRedirect();
    $this->actingAs($personne)->get(route('aide.index'))->assertSee('Utilisez votre second appareil');
    expect($personne->estRelais())->toBeTrue();
    $journal = Activity::where('log_name', 'assistance')->orderBy('id')->get();
    expect($journal->pluck('event')->all())->toBe(['ouvrir', 'consulter', 'acces', 'repondre'])
        ->and($journal->toJson())->not->toContain($personne->email, 'Lieu privé');
});

test('qui gère les accès lit le nom de la personne à aider, l’aide aux comptes lit pourquoi il est caché', function () {
    $item = AccessCase::factory()->for(User::factory()->create(['name' => 'Alix Ngoma']))->create();
    $fiche = route('admin.utilisateurs.voir', $item->user_id);
    $pages = [route('aide.assistance.consulter', $item), route('aide.assistance.index'), route('admin', ['demande' => 'assistance.'.$item->id])];

    $agent = agentInterne('administrateur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertSeeText('Alix Ngoma')->assertDontSeeText('Son nom est caché');
    }
    $this->get($pages[0])->assertSee('href="'.$fiche.'"', false);

    $aide = agentInterne('assistance');
    $this->actingAs($aide)->withSession(preuveDeSecondFacteur($aide));
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertDontSeeText('Alix Ngoma')->assertDontSee($fiche)
            ->assertSeeText('Son nom est caché : seule la gestion des accès voit qui a quel compte.');
    }
    $this->get($fiche)->assertForbidden();
});

test('répondre à une demande d’aide sans choisir se dit près du bouton, et confier reste possible', function () {
    $item = AccessCase::factory()->create();
    $aide = agentInterne('assistance');
    $page = $this->actingAs($aide)->withSession(preuveDeSecondFacteur($aide))->get(route('aide.assistance.consulter', $item))->assertOk()->getContent();
    // « required » fait dire au navigateur, puis à la page, ce qui manque ; confier n'attend aucune réponse.
    $formulaire = HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelector('main form[method="post"]');
    expect($formulaire->querySelectorAll('input[name="reponse"]:not([required])')->length)->toBe(0)
        ->and($formulaire->querySelector('button[value="repondre"]')->hasAttribute('formnovalidate'))->toBeFalse()
        ->and($formulaire->querySelector('button[value="acces"]')->hasAttribute('formnovalidate'))->toBeTrue();
});

test('un agent révoqué ne peut ni relire un cas ni répondre depuis un écran resté ouvert', function () {
    $item = AccessCase::factory()->create();
    $agent = agentInterne('assistance');
    $url = route('aide.assistance.consulter', $item);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($url)->assertOk();
    $agent->fresh()->removeRole('assistance');
    $this->post($url, ['revision' => 1, 'geste' => 'repondre', 'reponse' => 'recuperation'])->assertForbidden();
    $this->get($url)->assertForbidden();
    expect($item->fresh()->status)->toBe('ouverte');
});

test('une adresse réutilisée ne révèle aucune ancienne invitation, une invitation propre échue est signalée sans montrer la note', function () {
    $avant = User::factory()->create();
    $email = $avant->email;
    $invitation = SchoolInvitation::factory()->gestionnaire()->echue()->create(['recipient_id' => $avant->id, 'email' => $email, 'verification_note' => 'Trace privée']);
    $avant->update(['email' => 'change@example.test']);
    $autre = User::factory()->create(['email' => $email]);
    $this->actingAs($autre)->get(route('aide.index'))->assertDontSee($invitation->id);
    $this->post(route('aide.ouvrir'), ['motif' => 'acces', 'invitation' => $invitation->id, 'accord' => 1])->assertNotFound();
    $propre = SchoolInvitation::factory()->gestionnaire()->echue()->create(['recipient_id' => $autre->id, 'email' => $email, 'verification_note' => 'Note confidentielle']);
    $this->post(route('aide.ouvrir'), ['motif' => 'acces', 'invitation' => $propre->id, 'accord' => 1])->assertRedirect();
    $agent = agentInterne('assistance');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('aide.assistance.consulter', AccessCase::sole()))
        ->assertSee('Son invitation a expiré')->assertSee('Personne ne dirige ce lieu en ce moment.')->assertDontSee('Note confidentielle')->assertDontSee($email);
});

test('la personne choisit le mauvais site, seule sa direction peut répondre et ne voit pas la fonction exercée ailleurs', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 615932, 'public_slug' => 'ecole', 'label' => 'Nord']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $voisin = Campus::factory()->for($site->institution)->create(['label' => 'Centre confidentiel']);
    $autre = SchoolMembership::factory()->directeurDuSite($voisin)->create();
    $poste = SchoolMembership::factory()->gestionnaire($voisin)->create();
    $compte = $poste->user;
    $this->actingAs($compte)->post(route('aide.ouvrir'), ['motif' => 'acces', 'mandat' => $poste->id, 'numero' => 615932, 'accord' => 1])->assertRedirect();
    $item = AccessCase::sole();
    $agent = agentInterne('assistance');
    $url = route('aide.assistance.consulter', $item);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($url)->assertSee('Son rôle concerne un autre lieu')->assertDontSee('Centre confidentiel');
    $this->post($url, ['revision' => 1, 'geste' => 'direction'])->assertRedirect();
    $champs = ['revision' => 2, 'reponse' => 'ecole'];
    $this->actingAs($autre->user)->get(route('aide.direction.index', $autre))->assertDontSee($compte->name);
    $this->post(route('aide.direction.repondre', [$autre, $item]), $champs)->assertNotFound();
    $this->actingAs($direction->user)->get(route('aide.direction.index', $direction))
        ->assertRedirect(route('ecole.page.difficultes.index', $site->public_number));
    $this->get(route('ecole.page.difficultes.index', $site->public_number))->assertSee($compte->name)->assertDontSee('Centre confidentiel')->assertDontSee($poste->id);
    $this->post(route('aide.direction.repondre', [$direction, $item]), $champs)->assertRedirect();
    expect($compte->schoolMemberships()->count())->toBe(1);
});

test('un mandat échu et un mandat suspendu sont distingués sans rouvrir l’accès', function (string $statut, string $etat) {
    $mandat = SchoolMembership::factory()->gestionnaire(Campus::factory()->create())->create($statut === 'suspendu' ? ['status' => 'suspendu'] : ['ends_at' => now()->subDay()]);
    $this->actingAs($mandat->user)->post(route('aide.ouvrir'), ['motif' => 'acces', 'accord' => 1, 'mandat' => $mandat->id])->assertRedirect();
    $agent = agentInterne('assistance');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('aide.assistance.consulter', AccessCase::sole()))->assertSee($etat);
})->with([['suspendu', 'Son rôle dans cette école : suspendu.'], ['expire', 'Son rôle dans cette école : échu.']]);

test('demander une fermeture ne vaut ni transfert de compte ni départ et peut être annulé par son auteur', function () {
    $mandat = SchoolMembership::factory()->gestionnaire(Campus::factory()->create())->create();
    $this->actingAs($mandat->user)->post(route('aide.ouvrir'), ['motif' => 'fermeture', 'accord' => 1])->assertRedirect();
    $item = AccessCase::sole();
    $url = route('aide.retirer', $item);
    $this->actingAs(User::factory()->create())->post($url, ['revision' => 1])->assertNotFound();
    $this->actingAs($mandat->user)->post($url, ['revision' => 1])->assertRedirect();
    $this->get(route('ecole.espace', $mandat))->assertOk();
    expect($item->refresh()->status)->toBe('retiree');
});

test('une demande transmise revient à l’assistance quand plus aucune direction ne peut répondre', function (string $rupture) {
    $site = Campus::factory()->publiee()->create(['public_number' => 615932, 'public_slug' => 'ecole']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $compte = SchoolMembership::factory()->gestionnaire($site)->create()->user;
    $this->actingAs($compte)->post(route('aide.ouvrir'), ['motif' => 'acces', 'numero' => 615932, 'accord' => 1])->assertSessionHasNoErrors();
    $item = AccessCase::sole();
    $agent = agentInterne('assistance');
    $url = route('aide.assistance.consulter', $item);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, ['revision' => 1, 'geste' => 'direction'])->assertRedirect();
    $this->get(route('aide.assistance.index'))->assertDontSee($url);
    $this->get($url)->assertNotFound();
    $this->post($url, ['revision' => 2, 'geste' => 'repondre', 'reponse' => 'vacance'])->assertNotFound();

    $rupture === 'direction retirée'
        ? $direction->forceFill(['status' => 'retire', 'revoked_at' => now()])->save()
        : $site->forceFill(['private_status' => 'suspendu'])->save();

    $this->get(route('aide.assistance.index'))->assertSee($url);
    $this->get($url)->assertOk();
    $this->post($url, ['revision' => 2, 'geste' => 'repondre', 'reponse' => 'vacance'])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($compte)->get(route('aide.index'))->assertSee('Réponse disponible · Assistance NTanova');
})->with(['direction retirée', 'espace suspendu']);

test('une fonction sur tout l’établissement sans décideur est distinguée d’une fonction simplement active', function () {
    $mandat = SchoolMembership::factory()->create(['role' => RoleEcole::ResponsableDePage, 'campus_id' => null]);
    $this->actingAs($mandat->user)->post(route('aide.ouvrir'), ['motif' => 'acces', 'mandat' => $mandat->id, 'accord' => 1])->assertSessionHasNoErrors();
    $agent = agentInterne('assistance');
    $url = route('aide.assistance.consulter', AccessCase::sole());
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($url)
        ->assertSee('Son rôle dans cette école : actif.')->assertSee('Personne ne dirige toute l’école en ce moment.');
    SchoolMembership::factory()->directeurEtablissement($mandat->institution)->create();
    $this->get($url)->assertDontSee('Personne ne dirige');
});

test('répondre sans choisir de démarche ramène au diagnostic avec la consigne, sans page d’erreur', function () {
    $item = AccessCase::factory()->create();
    $agent = agentInterne('assistance');
    $url = route('aide.assistance.consulter', $item);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->from($url)->post($url, ['revision' => 1, 'geste' => 'repondre'])
        ->assertRedirect($url)->assertSessionHasErrors(['reponse' => 'Choisis la prochaine démarche avant de répondre.']);
    expect($item->fresh()->status)->toBe('ouverte');
});
