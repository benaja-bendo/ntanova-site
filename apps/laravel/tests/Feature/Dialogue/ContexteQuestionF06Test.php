<?php

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\SchoolEnquiry;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;

it('F06.1 : conserve le groupe Conversation et la classe CM2 jusqu’à la réponse et au retour sur la page, en séparant Non lu et À traiter', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create([
        'public_number' => 760101,
        'public_slug' => 'centre-langues-f06',
        'label' => 'Campus Centre',
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    CampusFee::factory()->for($site)->create([
        'cycle' => 'primaire',
        'level_label' => 'CM2',
        'minimum' => 25000,
        'maximum' => null,
        'period' => 'mois',
        'confirmed_on' => now('Africa/Brazzaville')->toDateString(),
    ]);

    $programme = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation',
        'title' => 'Anglais',
        'public_code' => 'anglais',
        'sessions' => [[
            'code' => 'conversation',
            'title' => 'Conversation',
            'days' => [2, 4],
            'starts_at' => '18:30',
            'ends_at' => '20:00',
            'status' => 'inscriptions_ouvertes',
        ]],
    ]);

    $fonction = SchoolFunction::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'name' => 'Secrétariat',
        'permissions' => [PermissionEcole::RepondreQuestions->value],
    ]);
    $secretariat = SchoolMembership::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Personnel,
        'school_function_id' => $fonction->id,
    ]);

    // 1. Sur la fiche publique avec groupe=conversation, le lien utilise les codes publics (jamais l'UUID interne)
    $this->get($site->adressePublique().'/?formation=anglais&groupe=conversation')
        ->assertOk()
        ->assertSee('formation=anglais', false)
        ->assertSee('groupe=conversation', false)
        ->assertDontSee($programme->id, false);

    // 2. Visiteur déconnecté : la redirection vers login conserve l'URL complète avec formation & groupe
    $urlQuestion = route('dialogue.ecrire', [$site->public_number, 'formation' => 'anglais', 'groupe' => 'conversation', 'sujet' => 'formation']);
    $this->get($urlQuestion)->assertRedirect(route('login'));
    expect(session('url.intended'))->toContain('formation=anglais')->toContain('groupe=conversation');

    // 3. Après connexion, le contexte exact (Anglais · Conversation · 18 h 30) est affiché avant consentement
    $visiteur = User::factory()->create();
    $html = $this->actingAs($visiteur)->get($urlQuestion)
        ->assertOk()
        ->assertSeeText('Anglais · Conversation')
        ->assertSeeText('18 h 30')
        ->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $envoi = $doc->querySelector('input[name="envoi"]')->getAttribute('value');

    // Validation échouée (sans accord) : contexte préservé en 422
    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Prochaine session ?',
    ])->assertUnprocessable()->assertSeeText('Anglais · Conversation');

    // Envoi valide
    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Quelle est la prochaine session ?', 'accord' => '1',
    ])->assertRedirect();

    $message = SchoolEnquiry::sole();
    expect($message->context_kind)->toBe('groupe')
        ->and($message->program_public_code)->toBe('anglais')
        ->and($message->group_code)->toBe('conversation')
        ->and($message->context_label)->toBe('Anglais · Conversation')
        ->and($message->estNonLuPourEcole())->toBeTrue();

    // 4. Côté secrétariat : Non lu + À traiter ; l'ouverture efface Non lu SANS effacer À traiter !
    $this->actingAs($secretariat->user)->get(route('ecole.page.questions.index', $site->public_number))
        ->assertOk()
        ->assertSeeText('Non lu')
        ->assertSeeText('À traiter')
        ->assertSeeText('Anglais · Conversation');

    $this->get(route('ecole.page.questions.lire', [$site->public_number, $message]))
        ->assertOk()
        ->assertSeeText('Anglais · Conversation')
        ->assertSee('formation=anglais&amp;groupe=conversation', false);

    expect($message->fresh()->estNonLuPourEcole())->toBeFalse()
        ->and($message->fresh()->peutRepondreEcole())->toBeTrue();

    $this->get(route('ecole.page.questions.index', $site->public_number))
        ->assertOk()
        ->assertDontSeeText('Non lu')
        ->assertSeeText('À traiter');

    // 5. Réponse du secrétariat : Non lu côté visiteur + retour vers le groupe exact
    $this->post(route('ecole.page.questions.repondre', [$site->public_number, $message]), [
        'reponse' => 'Prochaine rentrée le 10 janvier.',
    ])->assertRedirect();

    expect($message->fresh()->estNonLuPourVisiteur())->toBeTrue();
    $this->actingAs($visiteur)->get(route('dialogue.index'))
        ->assertOk()->assertSeeText('Non lu')->assertSeeText('Réponse reçue');
    $this->get(route('dialogue.lire', $message))
        ->assertOk()
        ->assertSeeText('Prochaine rentrée le 10 janvier.')
        ->assertSee('formation=anglais&amp;groupe=conversation', false);
    expect($message->fresh()->estNonLuPourVisiteur())->toBeFalse();

    // 6. Sélection par classe CM2
    $this->get($site->adressePublique().'/?classe=primaire-cm2')
        ->assertOk()
        ->assertSee('classe=primaire-cm2', false);

    $htmlCm2 = $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$site->public_number, 'classe' => 'primaire-cm2']))
        ->assertOk()
        ->assertSeeText('CM2')
        ->getContent();
    $envoiCm2 = HTMLDocument::createFromString($htmlCm2, LIBXML_NOERROR)->querySelector('input[name="envoi"]')->getAttribute('value');
    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoiCm2, 'sujet' => 'inscription', 'question' => 'Places en CM2 ?', 'accord' => '1',
    ])->assertRedirect();

    $msgCm2 = SchoolEnquiry::query()->where('context_kind', 'classe')->sole();
    expect($msgCm2->class_code)->toBe('primaire-cm2')->and($msgCm2->context_label)->toBe('CM2');

    // 7. Incohérence entre sites ou groupe inexistant : refus explicite 404 (aucun repli silencieux)
    $autreSite = Campus::factory()->publiee()->create(['public_number' => 760102, 'public_slug' => 'autre-site-f06']);
    SchoolMembership::factory()->directeurDuSite($autreSite)->create();
    $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$autreSite->public_number, 'formation' => 'anglais', 'groupe' => 'conversation']))
        ->assertNotFound();
    $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$site->public_number, 'formation' => 'anglais', 'groupe' => 'inexistant']))
        ->assertNotFound();
});

it('F06.2 : bloque l’envoi si le groupe change entre ouverture et envoi, et prévient au retour si le groupe évolue ou disparaît après réponse', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 760201, 'public_slug' => 'centre-change-f06']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    $programme = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation',
        'title' => 'Anglais',
        'public_code' => 'anglais',
        'sessions' => [[
            'code' => 'conversation',
            'title' => 'Conversation',
            'days' => [2],
            'starts_at' => '18:30',
            'status' => 'inscriptions_ouvertes',
        ]],
    ]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    // Ouverture du formulaire pour Conversation (inscriptions ouvertes)
    $html = $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$site->public_number, 'formation' => 'anglais', 'groupe' => 'conversation']))
        ->assertOk()->getContent();
    $envoi1 = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('input[name="envoi"]')->getAttribute('value');

    // Le groupe passe à complet entre l'ouverture et l'envoi -> 409 sans basculement silencieux
    $programme->update([
        'sessions' => [[
            'code' => 'conversation',
            'title' => 'Conversation',
            'days' => [2],
            'starts_at' => '18:30',
            'status' => 'complet',
        ]],
    ]);

    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi1, 'sujet' => 'formation', 'question' => 'Toujours libre ?', 'accord' => '1',
    ])->assertConflict();
    expect(SchoolEnquiry::query()->count())->toBe(0);

    // Nouvelle ouverture après changement : envoi réussi
    $html2 = $this->get(route('dialogue.ecrire', [$site->public_number, 'formation' => 'anglais', 'groupe' => 'conversation']))
        ->assertOk()->assertSeeText('Groupe complet')->getContent();
    $envoi2 = HTMLDocument::createFromString($html2, LIBXML_NOERROR)->querySelector('input[name="envoi"]')->getAttribute('value');
    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi2, 'sujet' => 'formation', 'question' => 'Liste d’attente ?', 'accord' => '1',
    ])->assertRedirect();

    $message = SchoolEnquiry::sole();
    // Réponse de l'école puis modification de l'horaire du groupe -> avertissement explicite au retour
    $this->actingAs($direction->user)
        ->post(route('ecole.page.questions.repondre', [$site->public_number, $message]), ['reponse' => 'Oui, passez jeudi.'])
        ->assertRedirect();

    $programme->update([
        'sessions' => [[
            'code' => 'conversation',
            'title' => 'Conversation',
            'days' => [4],
            'starts_at' => '19:00',
            'status' => 'inscriptions_ouvertes',
        ]],
    ]);
    $this->actingAs($visiteur)->get(route('dialogue.lire', $message))
        ->assertOk()
        ->assertSeeText('ont changé depuis votre question');

    // Retrait complet du groupe -> avertissement explicite et lien sans groupe cassé
    $programme->update(['sessions' => []]);
    $this->actingAs($visiteur)->get(route('dialogue.lire', $message))
        ->assertOk()
        ->assertSeeText('n’est plus affiché sur la page actuelle');
});
