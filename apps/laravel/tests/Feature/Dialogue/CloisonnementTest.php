<?php

use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;

beforeEach(function () {
    $this->freezeSecond();
    $this->site = Campus::factory()->publiee()->create(['public_number' => 523480, 'public_slug' => 'centre']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->auteur = User::factory()->create();
    $this->message = SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => $this->auteur->id]);
    $this->lire = route('ecole.page.questions.lire', [$this->site->public_number, $this->message]);
    $this->repondre = route('ecole.page.questions.repondre', [$this->site->public_number, $this->message]);
});

test('la référence seule ne permet ni la lecture ni le retrait même en administration', function () {
    foreach ([User::factory()->create(), compteAdministrateur(), $this->direction->user] as $tiers) {
        $this->actingAs($tiers)->get(route('dialogue.index'))->assertOk()->assertDontSee($this->message->id);
        $this->get(route('dialogue.lire', $this->message))->assertNotFound()->assertDontSee($this->message->question);
        $this->post(route('dialogue.retirer', $this->message))->assertNotFound();
    }
    expect($this->message->fresh()->withdrawn_at)->toBeNull();
});

test('les messages suivent le mandat choisi et restent cloisonnés entre les sites et les établissements', function () {
    $nord = Campus::factory()->for($this->site->institution)->create();
    $directionNord = SchoolMembership::factory()->directeurDuSite($nord)->create();
    $page = SchoolMembership::factory()->gestionnaire($this->site)->for($directionNord->user)->create();
    $tiers = SchoolMembership::factory()->directeurEtablissement()->for($directionNord->user)->create();
    $this->actingAs($directionNord->user);
    $this->get(route('ecole.page.espace', $this->site->public_number))->assertOk()->assertDontSee(route('ecole.page.questions.index', $this->site->public_number));
    $this->get(route('ecole.dialogue.index', $page))->assertNotFound();
    $this->get(route('ecole.dialogue.index', $directionNord))->assertOk()->assertDontSee($this->message->id);
    foreach ([$this->direction, $page, $directionNord, $tiers] as $mandat) {
        $this->get(route('ecole.dialogue.lire', [$mandat, $this->message]))->assertNotFound();
        $this->post(route('ecole.dialogue.repondre', [$mandat, $this->message]), ['reponse' => 'Non'])->assertNotFound();
    }
    $directionGenerale = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->for($directionNord->user)->create();
    $this->get(route('ecole.page.questions.lire', [$this->site->public_number, $this->message, 'mandat' => $directionGenerale->id]))->assertOk()->assertSeeText($this->message->question);
    $this->get(route('ecole.dialogue.lire', [$directionNord, $this->message]))->assertNotFound();
    expect($this->message->fresh()->answered_at)->toBeNull();
});

test('un nouveau directeur ne répond jamais à sa propre question', function () {
    $mandat = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->for($this->auteur)->create();
    $this->actingAs($this->auteur)->get(route('ecole.page.questions.index', $this->site->public_number))->assertOk()->assertDontSee($this->message->id);
    $this->post(route('ecole.dialogue.repondre', [$mandat, $this->message]), ['reponse' => 'Non'])->assertNotFound();
    $this->get(route('dialogue.lire', $this->message))->assertOk();
});

test('les formulaires déjà ouverts sont bloqués après la perte du droit', function (string $etat) {
    $this->actingAs($this->direction->user)->get($this->lire)->assertOk();
    $envoi = app(TraiterQuestion::class)->preparer($this->auteur, $this->site);
    match ($etat) {
        'échu' => $this->direction->forceFill(['ends_at' => now()])->save(),
        'suspendu' => $this->direction->update(['status' => 'suspendu']),
        'retiré' => $this->direction->update(['status' => 'retire', 'revoked_at' => now()]),
        'site suspendu' => $this->site->forceFill(['private_status' => 'suspendu'])->save(),
        'école supprimée' => $this->site->institution->delete(),
    };
    $this->get($this->lire)->assertNotFound()->assertDontSee($this->message->question);
    $this->post($this->repondre, ['reponse' => 'Réponse tardive'])->assertNotFound();
    $this->post($this->repondre, ['reponse' => ''])->assertNotFound();
    $this->actingAs($this->auteur)->post(route('dialogue.envoyer', $this->site->public_number), [
        'envoi' => $envoi, 'accord' => 1, 'question' => 'Quels sont vos tarifs ?',
    ])->assertNotFound();
    $this->get(route('dialogue.lire', $this->message))->assertOk();
    expect(SchoolEnquiry::sole()->answer)->toBeNull();
})->with(['échu', 'suspendu', 'retiré', 'site suspendu', 'école supprimée']);

test('le retrait de la fiche publique ferme seulement les nouveaux envois', function () {
    $envoi = app(TraiterQuestion::class)->preparer($this->auteur, $this->site);
    $this->site->update(['publication' => 'retiree', 'retired_at' => now()]);
    $this->actingAs($this->auteur)->post(route('dialogue.envoyer', $this->site->public_number), [
        'envoi' => $envoi, 'accord' => 1, 'question' => 'Autre question',
    ])->assertNotFound();
    $this->actingAs($this->direction->user)->get($this->lire)->assertOk();
    $this->post($this->repondre, ['reponse' => 'Le jeudi'])->assertRedirect();
    $this->actingAs($this->auteur)->get(route('dialogue.lire', $this->message))->assertOk()->assertSeeText('Le jeudi');
    $this->site->forceFill(['private_status' => 'suspendu'])->save();
    $general = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $this->actingAs($general->user)->get(route('ecole.dialogue.lire', [$general, $this->message]))->assertNotFound();
});

test('retirer une question la rend inaccessible à la direction et conserve le fil de son auteur', function (bool $avecReponse) {
    $this->actingAs($this->direction->user)->get($this->lire)->assertOk();
    if ($avecReponse) {
        $this->post($this->repondre, ['reponse' => 'Le jeudi'])->assertRedirect();
    }
    $retrait = route('dialogue.retirer', $this->message);
    $this->actingAs($this->auteur)->post($retrait)->assertRedirect();
    $this->post($retrait)->assertRedirect();
    $this->get(route('dialogue.index'))->assertSeeText('Question retirée');
    $this->get(route('dialogue.lire', $this->message))->assertOk()->assertSeeText($this->message->question)
        ->assertSeeText('Cet échange reste dans votre compte.')->assertDontSee($retrait);
    $this->actingAs($this->direction->user)->get(route('ecole.page.questions.index', $this->site->public_number))->assertDontSee($this->message->id);
    $this->get($this->lire)->assertNotFound();
    $this->post($this->repondre, ['reponse' => 'Le samedi'])->assertNotFound();
    expect($this->message->fresh()->answer)->toBe($avecReponse ? 'Le jeudi' : null);
})->with([false, true]);
