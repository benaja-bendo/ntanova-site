<?php

use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;

beforeEach(function () {
    $this->auteur = User::factory()->create();
    $this->site = Campus::factory()->publiee()->create(['public_number' => 523481, 'public_slug' => 'test']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->envoyer = route('dialogue.envoyer', $this->site->public_number);
    $this->formulaire = [
        'envoi' => app(TraiterQuestion::class)->preparer($this->auteur, $this->site), 'sujet' => 'horaires',
        'question' => 'Quels sont les jours de cours ?', 'accord' => '1',
    ];
    $this->actingAs($this->auteur);
});

test('la fiche publique ne présente que la porte d’entrée quand une direction peut lire', function () {
    $url = $this->site->adressePublique().'/';
    $this->get($url)->assertOk()->assertHeaderMissing('Set-Cookie')->assertSee($this->envoyer)
        ->assertSeeText('Poser une question à l’école')->assertDontSee($this->direction->id)
        ->assertDontSee($this->direction->user->email);
    $this->direction->update(['status' => 'suspendu']);
    $this->get($url)->assertOk()->assertDontSee($this->envoyer)->assertDontSee('Poser une question à l’école');
});

test('ni la destination ni l’auteur ne changent après ouverture, même si le formulaire est incomplet', function (bool $incomplet) {
    $autre = Campus::factory()->for($this->site->institution)->publiee()->create(['public_number' => 523482, 'public_slug' => 'test-nord']);
    SchoolMembership::factory()->directeurDuSite($autre)->create();
    $champs = $this->formulaire;
    if ($incomplet) {
        unset($champs['accord']);
    }
    $this->post(route('dialogue.envoyer', $autre->public_number), $champs)->assertConflict()->assertDontSee($champs['question']);
    $this->post($this->envoyer, ['envoi' => 'invalide'] + $champs)->assertConflict();
    $this->actingAs(User::factory()->create())->post($this->envoyer, $champs)->assertConflict()->assertDontSee($champs['question']);
    $this->assertDatabaseCount('school_enquiries', 0);
})->with([false, true]);

test('le consentement vient du formulaire et les erreurs ne mémorisent pas une question en session', function () {
    $sansAccord = $this->formulaire;
    unset($sansAccord['accord']);
    $this->post($this->envoyer.'?accord=1', $sansAccord)->assertUnprocessable()
        ->assertSeeText('Confirmez que vous souhaitez transmettre')->assertSeeText($sansAccord['question'])
        ->assertSee($sansAccord['envoi'])->assertSessionMissing('_old_input');
    foreach ([['question' => '  '], ['question' => str_repeat('à', 801)], ['sujet' => 'secret'], ['sujet' => []]] as $erreur) {
        $this->post($this->envoyer, $erreur + $this->formulaire)->assertUnprocessable()->assertSessionMissing('_old_input');
    }
    $this->assertDatabaseCount('school_enquiries', 0);
});

test('après une coupure, rejouer un envoi est sans effet et ne rouvre pas un échange retiré', function () {
    $this->post($this->envoyer, $this->formulaire)->assertRedirect();
    $message = SchoolEnquiry::sole();
    $this->post($this->envoyer, $this->formulaire)->assertRedirect(route('dialogue.lire', $message));
    $this->post($this->envoyer, ['question' => 'Autre'] + $this->formulaire)->assertConflict();
    $this->post($this->envoyer, ['sujet' => 'frais'] + $this->formulaire)->assertConflict();
    $this->post(route('dialogue.retirer', $message))->assertRedirect();
    $this->post($this->envoyer, $this->formulaire)->assertConflict();
    expect(SchoolEnquiry::sole()->withdrawn_at)->not->toBeNull();
});

test('la limite d’envoi est propre au compte et n’empêche pas de retirer une question', function () {
    foreach (range(1, 5) as $essai) {
        $this->post($this->envoyer, $this->formulaire)->assertRedirect();
    }
    $this->post($this->envoyer, $this->formulaire)->assertTooManyRequests();
    $this->post(route('dialogue.retirer', SchoolEnquiry::sole()))->assertRedirect();
    $second = User::factory()->create();
    $this->actingAs($second)->post($this->envoyer, ['envoi' => app(TraiterQuestion::class)->preparer($second, $this->site)] + $this->formulaire)->assertRedirect();
});

test('une seule réponse explicite, sans erreur réaffichée dans une autre session', function () {
    $this->post($this->envoyer, $this->formulaire)->assertRedirect();
    $message = SchoolEnquiry::sole();
    $repondre = route('ecole.dialogue.repondre', [$this->direction, $message]);
    $this->actingAs($this->direction->user)->post($repondre.'?reponse=non', [])->assertUnprocessable()->assertSeeText('Écrivez votre réponse.');
    $this->post($repondre, ['reponse' => str_repeat('é', 1201)])->assertUnprocessable()->assertSessionMissing('_old_input');
    $this->post($repondre, ['reponse' => 'Le mardi'])->assertRedirect();
    $this->post($repondre, ['reponse' => 'Le mardi'])->assertRedirect();
    $this->post($repondre, ['reponse' => 'Le mercredi'])->assertConflict();
    $this->actingAs($this->auteur)->get(route('dialogue.lire', $message))->assertSeeText('Le mardi')
        ->assertDontSee('Le mercredi')->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('<meta name="robots" content="noindex">', false);
});
