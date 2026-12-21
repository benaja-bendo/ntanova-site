<?php

use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\AlerteDialogueEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

test('la question voyage sans coordonnées et la réponse arrive dans le compte', function () {
    Notification::fake();
    Mail::fake();
    $this->freezeSecond();
    $personne = User::factory()->create();
    $site = Campus::factory()->publiee()->create(['public_number' => 523480, 'public_slug' => 'centre', 'label' => 'Site Centre']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $ecrire = route('dialogue.ecrire', $site->public_number);
    $this->get($ecrire)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get($ecrire)->assertRedirect(route('verification.notice'));
    $html = $this->actingAs($personne)->get($ecrire)->assertOk()->assertSeeText('Site Centre')
        ->assertSeeText('Poser une question à l’école')->assertDontSee($direction->user->email)->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($doc->querySelector('input[name="accord"]')->hasAttribute('checked'))->toBeFalse();
    $contenu = [
        'envoi' => $doc->querySelector('input[name="envoi"]')->getAttribute('value'),
        'question' => 'Quels jours pour les cours <script>test</script> du soir ?',
        'accord' => '1',
        'user_id' => $direction->user_id, 'answer' => 'Réponse imposée', 'email' => 'ne-pas-copier@example.test',
    ];

    $this->post(route('dialogue.envoyer', $site->public_number), $contenu)->assertRedirect();
    $message = SchoolEnquiry::sole();
    expect($message->user_id)->toBe($personne->id)
        ->and($message->question)->toBe($contenu['question'])
        ->and($message->consented_at->equalTo(now()))->toBeTrue()
        ->and($message->answer)->toBeNull();
    $this->get(route('mon-compte'))->assertSee(route('dialogue.index'));
    $this->get(route('dialogue.index'))->assertSee(route('dialogue.lire', $message))->assertDontSee($contenu['question']);
    $this->actingAs($direction->user)->get(route('ecole.page.espace', $site->public_number))->assertSee(route('ecole.page.questions.index', $site->public_number));
    $this->get(route('ecole.page.questions.index', $site->public_number))->assertOk()
        ->assertSee(route('ecole.page.questions.lire', [$site->public_number, $message]))->assertDontSee($contenu['question']);
    $this->get(route('ecole.page.questions.lire', [$site->public_number, $message]))->assertOk()
        ->assertSeeText($contenu['question'])->assertDontSee('<script>test</script>', false)
        ->assertDontSee($personne->name)->assertDontSee($personne->email)->assertDontSee($personne->id)
        ->assertDontSee('ne-pas-copier@example.test');

    $this->post(route('ecole.dialogue.repondre', [$direction, $message]), ['reponse' => 'Le <b>mardi</b> à 18 h.'])->assertRedirect();
    $message->refresh();
    expect($message->answer_membership_id)->toBe($direction->id);
    $this->actingAs($personne)->get(route('dialogue.lire', $message))->assertOk()
        ->assertSeeText('Le <b>mardi</b> à 18 h.')->assertDontSee('<b>mardi</b>', false)
        ->assertDontSee($direction->user->name)->assertDontSee($direction->user->email)
        ->assertDontSee($direction->id)->assertDontSee($direction->user_id);
    $brut = json_encode(DB::table('school_enquiries')->sole(), JSON_THROW_ON_ERROR);
    expect($brut)->not->toContain('Quels jours', 'mardi', 'ne-pas-copier@example.test');
    expect($message->toArray())->not->toHaveKeys(['question', 'answer', 'user_id', 'answer_membership_id']);
    Mail::assertNothingSent();
    Notification::assertSentTo($direction->user, AlerteDialogueEcole::class, function ($notif) use ($personne): bool {
        $mail = $notif->toMail($personne);
        $texte = implode(' ', $mail->introLines);

        return ! str_contains($texte, 'Quels jours') && ! str_contains($texte, $personne->email);
    });
    Notification::assertSentTo($personne, AlerteDialogueEcole::class, function ($notif) use ($direction, $personne): bool {
        $mail = $notif->toMail($personne);
        $texte = implode(' ', $mail->introLines);

        return ! str_contains($texte, 'mardi') && ! str_contains($texte, $direction->user->email);
    });
});
