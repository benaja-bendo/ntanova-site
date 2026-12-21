<?php

use App\Actions\Messages\Deposer;
use App\Actions\Messages\Plafonds;
use App\Models\PublicRequest;
use Illuminate\Support\Facades\DB;

function essaiDeDepot(string $cle, int $revision, string $texte, bool $piege = false, string $connexion = '192.0.2.1'): array
{
    return app(Deposer::class)->handle('contact', ['message' => $texte, 'reponse' => 'non'], $cle, $revision, $connexion, $piege);
}

it('met à jour une demande non ouverte, conserve un retard et traite les conflits sans écraser un texte lu', function () {
    $cle = Deposer::cle('contact');
    $debut = essaiDeDepot($cle, 1, 'Premier');
    expect($debut['code'])->toBe('enregistree');
    expect(essaiDeDepot($cle, 3, 'Troisième'))->toBe(['code' => 'mise_a_jour', 'reference' => $debut['reference']]);
    expect(essaiDeDepot($cle, 2, 'Deuxième')['code'])->toBe('version_ancienne');
    expect(essaiDeDepot($cle, 2, 'Deuxième')['code'])->toBe('deja_enregistree');
    $initial = PublicRequest::query()->sole();
    expect($initial->contenu()['message'])->toBe('Troisième')->and($initial->versions[2]['late'])->toBeTrue();
    expect($initial->row_version)->toBe(3);
    $autre = essaiDeDepot($cle, 3, 'Conflit');
    expect($autre['code'])->toBe('suite')->and($autre['reference'])->not->toBe($initial->id);
    $initial->forceFill(['state' => 'ouverte', 'opened_at' => now()])->save();
    $suite = essaiDeDepot($cle, 4, 'Dernier');
    expect($suite['code'])->toBe('suite');
    expect(essaiDeDepot($cle, 5, 'Dernier'))->toBe(['code' => 'deja_enregistree', 'reference' => $suite['reference']]);
    expect($initial->fresh()->contenu()['message'])->toBe('Troisième');
    expect(PublicRequest::query()->find($suite['reference'])->handling['follows'])->toBe($initial->id);
    expect(essaiDeDepot($cle, 5, 'Encore')['code'])->toBe('suite');
    expect(essaiDeDepot($cle, 6, 'Trop')['code'])->toBe('limite_atteinte');
    $this->assertDatabaseCount('public_requests', 4);
});

it('refuse la neuvième écriture sans compter les renvois identiques', function () {
    $cle = Deposer::cle('contact');
    for ($i = 1; $i <= 8; $i++) {
        essaiDeDepot($cle, $i, 'Version '.$i);
    }
    expect(essaiDeDepot($cle, 10, 'Version 1')['code'])->toBe('deja_enregistree');
    expect(essaiDeDepot($cle, 9, 'Refus')['code'])->toBe('limite_atteinte');
    $message = PublicRequest::query()->sole();
    expect($message->handling['limit_reached_at'])->not->toBeNull()->and($message->versions)->toHaveCount(8);
    expect(DB::table('public_request_quotas')->where('bucket', Plafonds::jour())->value('writes'))->toBe(8);
});

it('refuse une clé altérée, d’une autre page ou expirée mais retrouve un ancien reçu inchangé', function () {
    $cle = Deposer::cle('contact');
    $debut = essaiDeDepot($cle, 1, 'Premier');
    expect(essaiDeDepot($cle.'faux', 1, 'Faux')['code'])->toBe('expiree');
    expect(essaiDeDepot(Deposer::cle('retrait'), 1, 'Faux')['code'])->toBe('expiree');
    expect(essaiDeDepot(Deposer::cle('contact', '812361'), 1, 'Faux')['code'])->toBe('expiree');
    $this->travel(8)->days();
    expect(essaiDeDepot($cle, 1, 'Premier'))->toBe(['code' => 'deja_enregistree', 'reference' => $debut['reference']]);
    expect(essaiDeDepot($cle, 2, 'Deuxième')['code'])->toBe('expiree');
    $this->assertDatabaseCount('public_requests', 1);
});

it('rend le texte et exige une action explicite après expiration', function () {
    config(['contributions.ouvertes' => true]);
    $page = $this->get('/contact/');
    $this->travel(8)->days();
    $donnees = ['message' => 'À conserver', 'origine' => 'pied', 'reponse' => 'non', 'revision' => 1];
    $refus = $this->post('/contact', [...$donnees, 'envoi' => $page->viewData('cle')])->assertConflict()->assertSee(['À conserver', 'Envoyer comme nouveau message']);
    $this->assertDatabaseCount('public_requests', 0);
    $this->post('/contact', [...$donnees, 'envoi' => $refus->viewData('cle')])->assertOk();
    $this->assertDatabaseCount('public_requests', 1);
});

it('isole le piège sans notification ni empreinte réseau lisible', function () {
    $cle = Deposer::cle('contact');
    essaiDeDepot($cle, 1, 'Piège', true);
    $message = PublicRequest::query()->sole();
    expect($message->notice_due_at)->toBeNull()->and($message->state)->toBe('indesirable');
    expect(DB::table('public_request_quotas')->pluck('bucket')->implode(' '))->not->toContain('192.0.2.1');
});

it('protège les plafonds de connexion et du jour sans consommer d’écriture refusée', function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(16, 0));
    $cle = Deposer::cle('contact');
    essaiDeDepot($cle, 1, 'Première création');
    for ($i = 2; $i <= 20; $i++) {
        essaiDeDepot(Deposer::cle('contact'), 1, 'Création '.$i);
    }
    expect(essaiDeDepot($cle, 2, 'Modification')['code'])->toBe('mise_a_jour');
    expect(essaiDeDepot(Deposer::cle('contact'), 1, 'Refusée')['code'])->toBe('plafond');
    expect(essaiDeDepot($cle, 1, 'Première création')['code'])->toBe('deja_enregistree');
    $jour = DB::table('public_request_quotas')->where('bucket', Plafonds::jour());
    expect($jour->value('writes'))->toBe(21);
    (clone $jour)->update(['writes' => 999]);
    expect(essaiDeDepot(Deposer::cle('contact'), 1, 'Autre réseau', false, '192.0.2.2')['code'])->toBe('enregistree');
    expect(essaiDeDepot(Deposer::cle('contact'), 1, 'Limite', false, '192.0.2.3')['code'])->toBe('plafond');
    expect($jour->value('writes'))->toBe(1000)->and($jour->value('limit_at'))->not->toBeNull();
    $this->travel(1)->day();
    expect(essaiDeDepot(Deposer::cle('contact'), 1, 'Lendemain')['code'])->toBe('enregistree');
});
