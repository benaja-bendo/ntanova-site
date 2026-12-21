<?php

use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 523481, 'public_slug' => 'test']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->auteur = User::factory()->create();
});

test('deux envois simultanés du même formulaire ne créent qu’une question', function () {
    $geste = ['question', ['compte' => $this->auteur->id, 'numero' => $this->site->public_number,
        'envoi' => app(TraiterQuestion::class)->preparer($this->auteur, $this->site)]];
    $resultats = $this->jouerEnSimultane([$geste, $geste]);
    expect(array_column($resultats, 'ok'))->toBe([true, true])
        ->and($resultats[0]['valeur'])->toBe($resultats[1]['valeur'])
        ->and(SchoolEnquiry::sole()->id)->toBe($resultats[0]['valeur']['id']);
});

test('les réponses simultanées de deux directions ne se remplacent pas', function () {
    $message = SchoolEnquiry::factory()->pourSite($this->site)->create();
    $generale = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $reponses = $this->jouerEnSimultane([
        ['reponse', ['compte' => $this->direction->user_id, 'mandat' => $this->direction->id, 'message' => $message->id, 'texte' => 'Le mardi']],
        ['reponse', ['compte' => $generale->user_id, 'mandat' => $generale->id, 'message' => $message->id, 'texte' => 'Le jeudi']],
    ]);
    $message->refresh();
    expect(array_filter(array_column($reponses, 'ok')))->toHaveCount(1)
        ->and(array_column($reponses, 'classe'))->toBe([HttpException::class])
        ->and($message->answer)->toBe($reponses[0]['ok'] ? 'Le mardi' : 'Le jeudi')
        ->and($message->answer_membership_id)->toBe($reponses[0]['ok'] ? $this->direction->id : $generale->id);
});

test('le retrait concurrent d’une question ferme toujours le fil côté école', function () {
    $message = SchoolEnquiry::factory()->pourSite($this->site)->create(['user_id' => $this->auteur->id]);
    $resultats = $this->jouerEnSimultane([
        ['retrait-question', ['compte' => $this->auteur->id, 'message' => $message->id]],
        ['reponse', ['compte' => $this->direction->user_id, 'mandat' => $this->direction->id, 'message' => $message->id, 'texte' => 'Le mardi']],
    ]);
    $message->refresh();
    expect($resultats[0]['ok'])->toBeTrue()
        ->and($message->withdrawn_at)->not->toBeNull()
        ->and(SchoolEnquiry::query()->pourDirection($this->direction)->exists())->toBeFalse()
        ->and($message->answer)->toBe($resultats[1]['ok'] ? 'Le mardi' : null);
    if (! $resultats[1]['ok']) {
        expect($resultats[1]['classe'])->toBe(ModelNotFoundException::class);
    }
});
