<?php

use App\Actions\Dialogue\DirectionJoignable;
use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\SchoolEnquiry;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\AlerteDialogueEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;

test('le contexte de formation est transmis depuis la page et la boucle Ma page apparait cote ecole', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 524101, 'public_slug' => 'centre-anglais', 'label' => 'Campus Centre']);
    $site->cycles()->create(['cycle' => 'autre_formation']);
    $programme = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation', 'title' => 'Anglais intensif soir', 'public_code' => 'anglais-soir',
    ]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    // Depuis la fiche publique avec une formation sélectionnée, le lien transmet le code public (pas l'UUID interne)
    $this->get($site->adressePublique().'/?formation=anglais-soir')
        ->assertOk()
        ->assertSee('formation=anglais-soir', false)
        ->assertDontSee($programme->id, false);

    $html = $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$site->public_number, 'formation' => $programme->id, 'sujet' => 'formation']))
        ->assertOk()
        ->assertSeeText('Anglais intensif soir')
        ->getContent();

    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $envoi = $doc->querySelector('input[name="envoi"]')->getAttribute('value');

    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Quels sont les jours de cours ?', 'accord' => '1',
    ])->assertRedirect();

    $message = SchoolEnquiry::sole();
    expect($message->program_id)->toBe($programme->id)
        ->and($message->context_label)->toBe('Anglais intensif soir');

    // Côté école : formation affichée + lien direct vers Formations sur Ma page
    $this->actingAs($direction->user)
        ->get(route('ecole.page.questions.lire', [$site->public_number, $message]))
        ->assertOk()
        ->assertSeeText('Anglais intensif soir')
        ->assertSee(route('ecole.page.formations', $site->public_number));
});

test('la direction peut deleguer les questions au secretariat ou a un gestionnaire de page', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 524102, 'public_slug' => 'delegation']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $gestionnaire = SchoolMembership::factory()->gestionnaire($site)->create();
    $visiteur = User::factory()->create();
    $message = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $visiteur->id]);

    // Sans délégation : le gestionnaire n'a pas accès, et le menu ne le propose pas
    $questions = route('ecole.page.questions.index', $site->public_number);
    $this->actingAs($gestionnaire->user)->get(route('ecole.page.espace', $site->public_number))->assertOk()->assertDontSee($questions);
    $this->actingAs($gestionnaire->user)->get(route('ecole.dialogue.index', $gestionnaire))->assertNotFound();

    // Le directeur délègue via l'écran équipe
    $this->actingAs($direction->user)
        ->post(route('equipe.questions', [$direction, $gestionnaire]), ['autoriser' => '1'])
        ->assertRedirect();

    expect($gestionnaire->refresh()->can_answer_enquiries)->toBeTrue();

    // Le gestionnaire voit désormais la boîte et peut répondre
    $this->actingAs($gestionnaire->user)
        ->get(route('ecole.page.espace', $site->public_number))->assertOk()->assertSee($questions);
    $this->get(route('ecole.page.questions.lire', [$site->public_number, $message]))->assertOk();
    $this->post(route('ecole.dialogue.repondre', [$gestionnaire, $message]), ['reponse' => 'Les cours sont du lundi au jeudi.'])->assertRedirect();
    expect($message->refresh()->answered_at)->not->toBeNull();

    // Une fonction Secrétariat (RoleEcole::Personnel) avec permission questions.repondre fonctionne aussi
    $fonction = SchoolFunction::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'name' => 'Secrétariat',
        'permissions' => [PermissionEcole::RepondreQuestions->value],
    ]);
    $secretaire = SchoolMembership::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Personnel,
        'school_function_id' => $fonction->id,
    ]);
    expect(app(DirectionJoignable::class)->handle($site, $direction->user))->toBeTrue();
    $this->actingAs($secretaire->user)->get(route('ecole.page.questions.lire', [$site->public_number, $message]))->assertOk();

    // Retrait de la délégation au gestionnaire : accès immédiatement coupé
    $this->actingAs($direction->user)
        ->post(route('equipe.questions', [$direction, $gestionnaire]), ['autoriser' => '0'])
        ->assertRedirect();
    $this->actingAs($gestionnaire->user)->get(route('ecole.dialogue.index', $gestionnaire))->assertNotFound();
});

test('fil borne avec suivi alterne anti-spam et cloture', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 524103, 'public_slug' => 'fil-borne']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();
    $message = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $visiteur->id]);

    // Impossible pour le visiteur de relancer avant la première réponse
    $this->actingAs($visiteur)->post(route('dialogue.suivre', $message), ['precision' => 'Relance précoce'])->assertConflict();

    // 1re réponse de l'école
    $this->actingAs($direction->user)
        ->post(route('ecole.dialogue.repondre', [$direction, $message]), ['reponse' => 'Passez lundi à 9 h.'])->assertRedirect();

    // Le visiteur envoie une précision (sans mémorisation en session en cas d'erreur)
    $this->actingAs($visiteur)->post(route('dialogue.suivre', $message), ['precision' => ''])
        ->assertUnprocessable()->assertSessionMissing('_old_input');
    $this->post(route('dialogue.suivre', $message), ['precision' => 'Quels documents apporter ?'])->assertRedirect();
    // Le bouton dit « Poser une autre question » : l'écran et la liste parlent ensuite de la même question.
    $this->get(route('dialogue.lire', $message))->assertOk()->assertSeeText('Question envoyée à l’établissement.')->assertDontSeeText('Précision');
    $this->get(route('dialogue.index'))->assertOk()->assertSeeText('Autre question en attente')->assertDontSeeText('Précision');

    // Anti-spam : pas deux messages consécutifs du visiteur sans réponse de l'école
    $this->post(route('dialogue.suivre', $message), ['precision' => 'Deuxième rafale'])->assertConflict();

    // L'école répond au suivi
    $this->actingAs($direction->user)
        ->post(route('ecole.dialogue.repondre', [$direction, $message]), ['reponse' => 'Un acte de naissance et 2 photos.'])->assertRedirect();

    $this->actingAs($visiteur)->get(route('dialogue.lire', $message))
        ->assertOk()
        ->assertSeeText('Quels documents apporter ?')
        ->assertSeeText('Un acte de naissance et 2 photos.');

    Notification::assertSentTo($direction->user, AlerteDialogueEcole::class);
    Notification::assertSentTo($visiteur, AlerteDialogueEcole::class);

    // Clôture par le visiteur : plus aucun message possible
    $this->post(route('dialogue.clore', $message))->assertRedirect();
    $this->post(route('dialogue.suivre', $message), ['precision' => 'Après clôture'])->assertConflict();
    $this->actingAs($direction->user)
        ->post(route('ecole.dialogue.repondre', [$direction, $message]), ['reponse' => 'Après clôture'])->assertConflict();
});

test('signalement abus par ecole et suspension de messagerie par admin', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 524104, 'public_slug' => 'anti-abus']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();
    $admin = agentInterne('administrateur');
    $message = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $visiteur->id]);

    // L'école signale un abus : l'échange est immédiatement clos
    $this->actingAs($direction->user)
        ->post(route('ecole.dialogue.signaler', [$direction, $message]), ['motif' => 'Propos injurieux répétés'])
        ->assertRedirect();

    expect($message->refresh()->abuse_reported_at)->not->toBeNull()
        ->and($message->closed_at)->not->toBeNull();

    // L'admin voit le signalement et suspend la messagerie du compte
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get(route('admin.utilisateurs.index', ['role' => 'abus']))
        ->assertOk()
        ->assertSeeText($visiteur->email)
        ->assertSeeText('Propos injurieux répétés');

    relireEtConfirmer(route('admin.utilisateurs.dialogue', $visiteur), [
        'geste' => 'bloquer', 'motif' => 'Abus confirmé envers un établissement',
    ])->assertRedirect();

    expect($visiteur->refresh()->estBloqueDialogue())->toBeTrue();

    // Le visiteur bloqué ne peut plus écrire aux écoles, mais peut encore lire ses anciens échanges
    $this->actingAs($visiteur)->get(route('dialogue.ecrire', $site->public_number))->assertForbidden();
    $this->get(route('dialogue.lire', $message))->assertOk();

    // L'admin rétablit ensuite la messagerie
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    relireEtConfirmer(route('admin.utilisateurs.dialogue', $visiteur), ['geste' => 'retablir'])->assertSessionHasNoErrors();

    $this->actingAs($visiteur->refresh())->get(route('dialogue.ecrire', $site->public_number))->assertOk();
});
