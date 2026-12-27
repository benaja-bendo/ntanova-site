<?php

use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Notifications\ReponseRepresentation;
use App\Support\AdressesEcole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(fn () => Notification::fake());

function verificationDirection(array $options = []): array
{
    return ['geste' => 'inviter', 'revision' => 1, 'canal' => 'appel', 'independant' => 1, 'date' => today()->toDateString(),
        'message' => 'Fonction confirmée sur le site.', 'note' => 'Contrôle indépendant fictif', ...$options];
}

test('la déclaration mène à une invitation nominative puis à une correction de page sans direction ni propriété', function () {
    $demandeur = User::factory()->create();
    $agent = agentInterne('gestionnaire_acces');
    $site = Campus::factory()->create();
    $item = SchoolReport::factory()->create(['author_id' => $demandeur->id, 'status' => 'rattache', 'campus_id' => $site->id]);
    $champs = ['role' => 'gestionnaire_de_page', 'signalement' => $item->id, 'message' => 'Secrétaire pour la page'];
    $this->actingAs($agent)->post(route('representation.envoyer'), $champs)->assertNotFound();
    $this->actingAs($demandeur)->get(route('representation.index', ['signalement' => $item->id]))->assertOk()->assertSee($site->institution->name);
    $this->post(route('representation.envoyer'), $champs)->assertSessionHasNoErrors();
    $this->post(route('representation.envoyer'), $champs)->assertSessionHasNoErrors();
    $demande = RepresentationRequest::sole();
    $url = route('admin.representation.decider', $demande);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.representation.index'))->assertOk()->assertSee('Secrétaire pour la page');
    $this->post($url, verificationDirection(['independant' => 0]))->assertSessionHasErrors('independant');
    // « Demain » se compte à l'heure du Congo, comme la règle : entre minuit et une heure, l'UTC est encore la veille.
    $this->post($url, verificationDirection(['date' => now('Africa/Brazzaville')->addDay()->toDateString()]))->assertSessionHasErrors('date');
    $this->post($url, verificationDirection(['geste' => 'preciser']))->assertSessionHasNoErrors();
    $this->post($url, verificationDirection(['revision' => 2]))->assertSessionHasErrors('demande');
    $this->actingAs($demandeur)->post(route('representation.reagir', $demande), ['geste' => 'repondre', 'revision' => 2, 'message' => 'Uniquement au Centre'])->assertSessionHasNoErrors();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer($url, verificationDirection(['revision' => 3]))->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    expect($invitation->recipient_id)->toBe($demandeur->id)->and($demande->refresh()->school_invitation_id)->toBe($invitation->id)
        ->and(DB::table('representation_requests')->value('verification_note'))->not->toContain('Contrôle indépendant')
        ->and(SchoolMembership::count())->toBe(0);
    $accepter = route('mon-compte.invitations.accepter', $invitation);
    $this->post($accepter)->assertNotFound();
    $this->actingAs($demandeur)->get(route('representation.index'))->assertDontSee('Contrôle indépendant');
    $this->post($accepter)->assertSessionHasNoErrors();
    $mandat = SchoolMembership::sole();
    expect($mandat->role)->toBe(RoleEcole::GestionnaireDePage);
    $this->get(route('ecole.espace', $mandat))->assertOk()->assertDontSee('Inviter une personne');
    $this->post(route('horaires.fiche', [$mandat, $site]), ['geste' => 'envoyer', 'horaires' => ['matin'], 'version' => 0, 'envoi' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('page_proposals', 1);
});

test('à minuit et demi au Congo, un appel daté du jour suffit à inviter, celui du lendemain non', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 23:30:00', 'UTC'));
    $demandeur = User::factory()->create();
    $agent = agentInterne('gestionnaire_acces');
    $item = SchoolReport::factory()->create(['author_id' => $demandeur->id, 'status' => 'rattache', 'campus_id' => Campus::factory()->create()->id]);
    $this->actingAs($demandeur)->post(route('representation.envoyer'), ['role' => 'gestionnaire_de_page', 'signalement' => $item->id, 'message' => 'Secrétaire pour la page'])->assertSessionHasNoErrors();
    $url = route('admin.representation.decider', RepresentationRequest::sole());

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post($url, verificationDirection(['date' => '2026-12-25']))->assertSessionHasErrors('date');
    relireEtConfirmer($url, verificationDirection(['date' => '2026-12-24']))->assertSessionHasNoErrors();
    expect(SchoolInvitation::query()->sole()->recipient_id)->toBe($demandeur->id);
});

test('la vérification attend la résolution des prétentions concurrentes et interdit l’autovalidation', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932]);
    $demandeur = agentInterne();
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($demandeur)->post(route('representation.envoyer'), ['numero' => '615932', 'role' => 'directeur', 'message' => 'Je suis la direction en poste'])->assertSessionHasNoErrors();
    $demande = RepresentationRequest::sole();
    $url = route('admin.representation.decider', $demande);
    $this->withSession(preuveDeSecondFacteur($demandeur))->post($url, verificationDirection())->assertForbidden();
    $autre = RepresentationRequest::factory()->create(['campus_id' => $site->id, 'role' => 'directeur']);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, verificationDirection())->assertSessionHasErrors('canal');
    expect(SchoolInvitation::count())->toBe(0);
    relireEtConfirmer(route('admin.representation.decider', $autre), verificationDirection(['geste' => 'refuser']))->assertSessionHasNoErrors();
    relireEtConfirmer($url, verificationDirection())->assertSessionHasNoErrors();
    expect(SchoolInvitation::sole()->role)->toBe(RoleEcole::Directeur)->and(Institution::count())->toBe(1);
    $this->travel(15)->days();
    $this->actingAs($demandeur)->get(route('representation.index'))->assertSee('Expirée');
    $this->post(route('mon-compte.invitations.accepter', SchoolInvitation::sole()))->assertSessionHasErrors('invitation');
    expect(SchoolMembership::count())->toBe(0);
});

test('une adresse réutilisée ne donne pas accès à une invitation du précédent titulaire', function () {
    $titulaire = User::factory()->create();
    $email = $titulaire->email;
    $site = Campus::factory()->create();
    $invitation = app(InviterDansUneEcole::class)->handle(compteAdministrateur(), $email, RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');
    $titulaire->update(['email' => 'ancienne@exemple.test']);
    $nouveau = User::factory()->create(['email' => $email]);
    $this->actingAs($nouveau)->get(route('mon-compte'))->assertDontSee($invitation->id);
    $this->post(route('mon-compte.invitations.accepter', $invitation))->assertNotFound();
    $this->post(route('mon-compte.invitations.refuser', $invitation))->assertNotFound();
    expect($nouveau->can('view', $invitation))->toBeFalse()->and(SchoolMembership::count())->toBe(0);
});

test('la démarche se retire, et une invitation arrivée entretemps ne crée aucun doublon', function () {
    $demande = RepresentationRequest::factory()->create();
    $agent = agentInterne('gestionnaire_acces');
    $site = $demande->campus;
    $personne = $demande->user;
    app(InviterDansUneEcole::class)->handle($agent, $personne->email, RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.representation.decider', $demande), verificationDirection())->assertSessionHasErrors('canal');
    $this->post(route('representation.reagir', $demande), ['geste' => 'retirer', 'revision' => 1])->assertNotFound();
    $this->actingAs($personne)->post(route('representation.reagir', $demande), ['geste' => 'retirer', 'revision' => 1])->assertSessionHasNoErrors();
    expect($demande->refresh()->status)->toBe('retiree')->and(SchoolInvitation::count())->toBe(1)->and(SchoolMembership::count())->toBe(0);
});

test('une direction arrivée à échéance ne bloque pas la reprise de l’école', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932]);
    $ancien = SchoolMembership::factory()->directeurDuSite($site)->create();
    $ancien->ends_at = now()->subDay();
    $ancien->save();
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($ancien->user)->post(route('representation.envoyer'), ['numero' => '615932', 'role' => 'directeur', 'message' => 'Je reprends la direction'])->assertSessionHasNoErrors();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer(route('admin.representation.decider', RepresentationRequest::sole()), verificationDirection())->assertSessionHasNoErrors();
    expect(SchoolInvitation::sole()->recipient_id)->toBe($ancien->user_id);
});

test('le chemin se lit à chaque étape, et la personne apprend la suite par courriel, sans le détail', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932]);
    $directrice = User::factory()->create();
    $agent = agentInterne('gestionnaire_acces');
    $page = route('representation.index');
    $this->actingAs($directrice)->post(route('representation.envoyer'), ['numero' => '615932', 'role' => 'directeur', 'message' => 'Je dirige cette école'])->assertSessionHasNoErrors();
    $demande = RepresentationRequest::sole();
    $url = route('admin.representation.decider', $demande);
    $this->get($page)->assertSeeText('Étape 2 sur 4')->assertSeeText('Vous n’avez rien à faire');

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, verificationDirection(['geste' => 'preciser', 'message' => 'Depuis quelle année ?']))->assertSessionHasNoErrors();
    Notification::assertSentTo($directrice, ReponseRepresentation::class, function (ReponseRepresentation $courriel) use ($directrice, $page): bool {
        $message = $courriel->toMail($directrice);

        return $message->actionUrl === $page && ! $courriel->refus && ! str_contains(json_encode($message->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Depuis quelle année');
    });
    $this->actingAs($directrice)->get($page)->assertSeeText('Étape 2 sur 4')->assertSeeText('NTanova attend votre réponse');
    $this->post(route('representation.reagir', $demande), ['geste' => 'repondre', 'revision' => 2, 'message' => 'Depuis 2019'])->assertSessionHasNoErrors();

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer($url, verificationDirection(['revision' => 3]))->assertSessionHasNoErrors();
    // L'invitation part avec son propre courriel : pas un second message pour la même réponse.
    Notification::assertSentToTimes($directrice, ReponseRepresentation::class, 1);
    $this->actingAs($directrice)->get($page)->assertSeeText('Étape 3 sur 4')->assertSeeText('Voir mon invitation')->assertDontSeeText('Ouvrir mon école');

    $this->post(route('mon-compte.invitations.accepter', SchoolInvitation::sole()))->assertSessionHasNoErrors();
    $mandat = SchoolMembership::sole();
    $this->get($page)->assertSeeText('Étape 4 sur 4')->assertSeeText('Ouvrir mon école')->assertSee(AdressesEcole::espace($mandat), false);
    $this->get(AdressesEcole::espace($mandat))->assertOk();

    // Espace de l'école suspendu : le rôle reste, la porte est fermée. La page ne promet pas un accès qui répond « introuvable ».
    $site->forceFill(['private_status' => 'suspendu'])->save();
    $this->get(AdressesEcole::espace($mandat))->assertNotFound();
    $this->get($page)->assertDontSeeText('Votre accès est ouvert')->assertDontSeeText('Ouvrir mon école')->assertDontSeeText('Refaire une demande')->assertSeeText('fermé pour le moment');
    $site->forceFill(['private_status' => 'ouvert'])->save();

    app(RetirerMandat::class)->handle($mandat, 'Erreur de personne', $agent);
    $this->get($page)->assertOk()->assertDontSeeText('Étape')->assertDontSeeText('Ouvrir mon école')->assertSeeText('Accès · Retiré')->assertSeeText('Refaire une demande');
});

test('un espace privé fermé se dit, sur la demande comme dans « Mon compte », sans rien ouvrir', function (string $etat) {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932]);
    $demande = RepresentationRequest::factory()->create(['campus_id' => $site->id, 'role' => 'directeur']);
    $personne = $demande->user;
    $compte = route('mon-compte');
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer(route('admin.representation.decider', $demande), verificationDirection())->assertSessionHasNoErrors();
    $this->actingAs($personne)->get($compte)->assertSeeText('Acceptée : consultez vos invitations.');
    $this->post(route('mon-compte.invitations.accepter', SchoolInvitation::sole()))->assertSessionHasNoErrors();
    $this->get($compte)->assertSeeText('Votre accès est ouvert.')->assertDontSeeText('consultez vos invitations')->assertDontSeeText('fermé pour le moment');

    $site->forceFill(['private_status' => $etat])->save();
    $nom = $site->institution->name;
    foreach ([$compte, route('mon-compte.espaces')] as $page) {
        $this->get($page)->assertOk()->assertSeeText($nom)->assertSeeText('L’espace de cette école est fermé pour le moment. Votre rôle est gardé.')
            ->assertDontSeeText('Votre accès est ouvert.')->assertDontSeeText('Accéder à mon école')->assertDontSeeText('Aucun accès actif');
    }

    // Une autre personne suit « Je représente cette école » : une phrase, aucun formulaire. Un envoi parti d'avant ne crée rien.
    $this->actingAs(User::factory()->create())->get($formulaire = route('representation.index', ['numero' => '615932']))->assertOk()
        ->assertSeeText($nom)->assertSeeText('aucune demande ne peut partir')->assertDontSeeText('Demander la vérification');
    $this->from($formulaire)->post(route('representation.envoyer'), ['numero' => '615932', 'role' => 'directeur', 'message' => 'Je dirige cette école'])->assertRedirect($formulaire);
    expect(RepresentationRequest::count())->toBe(1)->and(SchoolInvitation::count())->toBe(1)->and(SchoolMembership::count())->toBe(1);

    $site->forceFill(['publication' => 'retiree', 'retired_at' => now()])->save();
    $this->get($formulaire)->assertNotFound();
})->with(['suspendu', 'a_verifier']);

test('un refus se lit dans le compte et s’annonce par courriel, et la relecture n’envoie rien', function () {
    $demande = RepresentationRequest::factory()->create(['campus_id' => Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932])->id]);
    $agent = agentInterne('gestionnaire_acces');
    $url = route('admin.representation.decider', $demande);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, ['geste' => 'refuser', 'revision' => 1, 'message' => 'L’école ne vous connaît pas'])->assertRedirect();
    Notification::assertNothingSent();
    relireEtConfirmer($url, ['geste' => 'refuser', 'revision' => 1, 'message' => 'L’école ne vous connaît pas'])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($demande->user, ReponseRepresentation::class, 1);
    $this->actingAs($demande->user)->get(route('representation.index'))->assertSeeText('L’école ne vous connaît pas')->assertDontSeeText('Étape')->assertSeeText('Refaire une demande');
    expect(SchoolMembership::count())->toBe(0);
});

test('demander une école déjà dirigée ne dit pas qui la dirige, et propose d’en changer', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'demo', 'public_number' => 615932]);
    $en_poste = SchoolMembership::factory()->directeurDuSite($site)->create();
    $page = route('representation.index', ['numero' => '615932']);
    $this->actingAs(User::factory()->create())->get($page)->assertOk()->assertSeeText('Une demande ne donne aucun accès')->assertSeeText('Ce n’est pas votre école ?');
    $this->post(route('representation.envoyer'), ['numero' => '615932', 'role' => 'directeur', 'message' => 'Je dirige cette école'])->assertSessionHasNoErrors();
    $this->get(route('representation.index'))->assertSeeText('Étape 2 sur 4')->assertDontSee($en_poste->user->name)->assertDontSee($en_poste->user->email);
});
