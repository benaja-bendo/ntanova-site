<?php

use App\Models\Campus;
use App\Models\PublicRequest;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/* Un message se lit, se règle et se classe sur un seul écran, avec les mots de NTanova, pas ceux du formulaire public. */

beforeEach(function () {
    $this->message = fn (string $nature, array $contenu = [], array $champs = []): PublicRequest => PublicRequest::factory()->create($champs + ['kind' => $nature,
        'versions' => [1 => ['content' => $contenu + ['origine' => 'fiche', 'reponse' => 'non'], 'received_at' => now()->toIso8601String(), 'late' => false]]]);
    $this->agir = fn (User $agent, PublicRequest $message, array $champs): TestResponse => $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.messages.agir', $message), $champs + ['version' => $message->refresh()->row_version]);
    $this->lire = fn (User $agent, PublicRequest $message): TestResponse => ouvrirEnInterne($agent, route('admin.messages.detail', $message))->assertOk();
    $this->file = fn (User $agent): TestResponse => ouvrirEnInterne($agent, route('admin.messages.index'))->assertOk();
});

test('le titre et les réponses d’un message parlent à NTanova', function () {
    $admin = agentInterne();
    $retrait = ($this->message)('retrait', ['aRetirer' => 'tel', 'precision' => 'Ce n’est plus le bon numéro.', 'nomPersonne' => 'Personne Fictive', 'reponse' => 'email', 'coordonnee' => 'essai@exemple.test'], ['reply_channel' => 'email', 'reply_state' => 'a_faire']);
    ($this->agir)($admin, $retrait, ['geste' => 'ouvrir'])->assertRedirect();
    ($this->lire)($admin, $retrait)->assertSeeText('À retirer de la page')->assertSeeText('Un numéro de téléphone')->assertSeeText('Écrit depuis')->assertSeeText('Page d’une école')
        ->assertDontSeeText(['Demander un retrait', 'Que souhaitez-vous', 'Venu de', 'Votre nom', 'Votre numéro', 'fiche', 'Fiche']);

    $contact = ($this->message)('contact', ['message' => 'Question fictive']);
    ($this->agir)($admin, $contact, ['geste' => 'ouvrir']);
    ($this->lire)($admin, $contact)->assertSeeText('Aucune réponse demandée')->assertDontSeeText(['Votre message', 'Écrire à NTanova', 'je ne souhaite']);
    $erreur = ($this->message)('erreur', ['information' => 'frais', 'correction' => 'Le prix a changé.', 'source' => 'passage']);
    ($this->agir)($admin, $erreur, ['geste' => 'ouvrir']);
    ($this->lire)($admin, $erreur)->assertSeeText('Est allé sur place')->assertDontSeeText('Je suis passé');
    ($this->file)($admin)->assertDontSeeText(['Demander un retrait', 'Signaler une erreur', 'Proposer une école absente', 'demande(s)']);
});

test('ouvrir un message ne dit pas « Geste enregistré », et chaque geste dit ce qu’il a fait', function () {
    $admin = agentInterne();
    $message = ($this->message)('contact', ['message' => 'Question fictive']);
    ($this->agir)($admin, $message, ['geste' => 'ouvrir'])->assertSessionMissing('status');
    ($this->agir)($admin, $message, ['geste' => 'attendre'])->assertSessionHas('status', 'Mis en attente. Ce message reste dans la liste, après les autres.');
    ($this->agir)($admin, $message, ['geste' => 'reprendre'])->assertSessionHas('status', 'Tu as repris ce message.');
});

test('un message de contact se répond et se classe en un seul envoi, puis ne revient pas', function (string $role) {
    $agent = agentInterne($role);
    $message = ($this->message)('contact', ['message' => 'Question fictive', 'reponse' => 'email', 'coordonnee' => 'essai@exemple.test'], ['reply_channel' => 'email', 'reply_state' => 'a_faire']);
    ($this->agir)($agent, $message, ['geste' => 'ouvrir'])->assertRedirect();
    ($this->lire)($agent, $message)->assertSeeText('essai@exemple.test')->assertSeeText('J’ai répondu');

    // Sans dire si la personne a eu sa réponse, rien n'est classé.
    ($this->agir)($agent, $message, ['geste' => 'classer'])->assertSessionHasErrors(['demande' => 'Dis d’abord si tu as répondu à cette personne.']);
    expect($message->refresh()->state)->toBe('ouverte');

    ($this->agir)($agent, $message, ['geste' => 'classer', 'reponse' => 'faite', 'jour' => now('Africa/Brazzaville')->toDateString()])->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.messages.index'))->assertSessionHas('status', 'C’est classé.');
    expect($message->refresh())->state->toBe('close')->decision->toBe('traitee')->reply_state->toBe('faite');
    ($this->file)($agent)->assertDontSee($message->id);
    ouvrirEnInterne($agent, route('admin'))->assertOk()->assertDontSee('messages.'.$message->id);
})->with(['administrateur', 'fondateur']);

test('le rôle fondateur règle un message, aucun autre rôle ne le peut', function (string $role) {
    $agent = agentInterne($role);
    $message = ($this->message)('absente', ['nomEcole' => 'École Fictive', 'ville' => 'Oyo'], ['opened_at' => now(), 'state' => 'ouverte']);
    ($this->agir)($agent, $message, ['geste' => 'classer', 'decision' => 'non_retenue'])->assertForbidden();
    $this->post(route('admin.messages.ecole', $message), ['version' => 1])->assertForbidden();
    ouvrirEnInterne($agent, route('admin.messages.index'))->assertForbidden();
    expect($message->refresh()->state)->toBe('ouverte');

    $fondateur = agentInterne('fondateur');
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))->post(route('admin.messages.ecole', $message), ['version' => 1])->assertRedirect(route('admin.catalogue.ajouter'));
    ($this->agir)($fondateur, $message, ['geste' => 'classer', 'decision' => 'introuvable', 'note' => 'Rien à cette adresse.'])->assertSessionHasNoErrors();
    expect($message->refresh())->state->toBe('close')->decision->toBe('introuvable');
})->with(['relecteur', 'decideur', 'publication', 'assistance', 'gestionnaire_acces']);

test('la liste nomme l’école et mène à son dossier, sans montrer le message', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 700641, 'public_slug' => 'manguiers', 'city' => 'Brazzaville']);
    $site->institution->update(['name' => 'Les Manguiers']);
    ($this->message)('erreur', ['information' => 'frais', 'correction' => 'Texte réservé'], ['campus_id' => $site->id]);
    ($this->message)('contact', ['message' => 'Question réservée']);
    $retrait = ($this->message)('retrait', ['aRetirer' => 'tel', 'reponse' => 'email'], ['campus_id' => $site->id, 'received_at' => now()->addMinute(), 'reply_channel' => 'email', 'reply_state' => 'a_faire']);

    ($this->file)(agentInterne())->assertSeeText('Les Manguiers')->assertSee(route('admin.catalogue.site', $site))
        ->assertDontSeeText(['Texte réservé', 'Question réservée'])->assertSeeInOrder([$retrait->id, 'Une erreur sur une page', 'Un message pour NTanova']);
});
