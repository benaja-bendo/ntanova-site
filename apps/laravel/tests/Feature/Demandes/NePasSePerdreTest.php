<?php

use App\Support\MessageDeSuivi;
use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;

require_once __DIR__.'/../Admin/demandes.php';

beforeEach(fn () => $this->seed(RoleSeeder::class));

dataset('quatre écrans', [
    'une rubrique' => ['rubriques', 'envoyee', 'acceptee', 'admin.rubriques.index'],
    'une formation' => ['formations', 'envoyee', 'acceptee', 'admin.formations.index'],
    'des horaires' => ['horaires', 'envoyee', 'acceptee', 'admin.relecture'],
    'une autorisation' => ['accords', 'soumis', 'verifie', 'admin.accords'],
]);

test('après « Accepter », le retour vise le bouton « Publier » de la même demande', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [, $item] = demandeDe($source, $envoyee);
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route($ecran))->getContent(), LIBXML_NOERROR);
    $retour = appuyer($agent, $page, 'Accepter')->assertSessionHasNoErrors()->headers->get('Location');
    expect($retour)->toEndWith('#publier-'.$item->id);
    $page = HTMLDocument::createFromString($this->get($retour)->assertOk()->assertSeeText('Accepté, pas encore en ligne. Il reste à publier.')->getContent(), LIBXML_NOERROR);
    expect(trim((string) $page->querySelector('#publier-'.$item->id.' button')?->textContent))->toBe('Publier');
})->with('quatre écrans');

test('après « Publier », on lit la demande traitée, puis la suivante', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [, $faite] = demandeDe($source, $acceptee);
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route($ecran))->getContent(), LIBXML_NOERROR);
    [, $suivante] = demandeDe($source, $envoyee);
    $retour = appuyer($agent, $page, 'Publier')->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'C’est publié. La page publique se vérifie toute seule dans les cinq minutes.')->headers->get('Location');
    expect($retour)->toBe(route($ecran));
    $html = $this->get($retour)->assertOk()->assertSeeTextInOrder(['La demande que tu viens de traiter', $faite->campus->institution->name, 'Ensuite', $suivante->campus->institution->name])->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($page->querySelector('.demande-traitee #demande-'.$faite->id))->not->toBeNull()
        ->and($page->querySelectorAll('[id="demande-'.$faite->id.'"]')->length)->toBe(1)
        ->and($page->querySelector('.demande-traitee [data-principal]'))->toBeNull();
    // Une visite plus tard, la page ne parle plus que de ce qui reste.
    $this->get(route($ecran))->assertOk()->assertDontSeeText('La demande que tu viens de traiter');
})->with('quatre écrans');

test('après « Refuser », la demande refusée se relit avant la suivante, sans autre geste', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [, $item] = demandeDe($source, $envoyee);
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route($ecran))->getContent(), LIBXML_NOERROR);
    $retour = appuyer($agent, $page, 'Refuser', ['message' => 'Déjà dit.', 'motif' => 'Déjà dit.'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Proposition refusée. La page publique ne change pas.')->headers->get('Location');
    $page = HTMLDocument::createFromString($this->get($retour)->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('.demande-traitee #demande-'.$item->id))->not->toBeNull()
        ->and($page->querySelectorAll('.demande-traitee button')->length)->toBe(0);
})->with([
    'une rubrique' => ['rubriques', 'envoyee', 'acceptee', 'admin.rubriques.index'],
    'des horaires' => ['horaires', 'envoyee', 'acceptee', 'admin.relecture'],
    'une autorisation' => ['accords', 'soumis', 'verifie', 'admin.accords'],
]);

test('la demande traitée annonce combien il en reste, et mène à la suivante', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [, $faite] = demandeDe($source, $acceptee);
    $agent = agentInterne('fondateur');
    $lire = fn (array $filtre = []): HTMLDocument => HTMLDocument::createFromString($this->withSession([MessageDeSuivi::TRAITEE => $faite->id])->get(route($ecran, $filtre))->assertOk()->getContent(), LIBXML_NOERROR);
    $ligne = fn (HTMLDocument $page): ?string => ($p = $page->querySelector('.demande-traitee > .reste')) ? trim((string) preg_replace('/\s+/u', ' ', $p->textContent)) : null;
    ouvrirEnInterne($agent, route($ecran));
    // Ce qui est déjà en ligne, et se vérifie tout seul, n'attend plus personne.
    $source === 'horaires' || demandeDe($source, $source === 'accords' ? 'diffuse' : 'diffusee');
    expect($ligne($lire()))->toBeNull();
    demandeDe($source, $envoyee);
    $page = $lire();
    expect($ligne($page))->toBe('Il en reste une · Voir la suivante')
        ->and($page->querySelector('.demande-traitee > .reste a')->getAttribute('href'))->toBe('#suivante')
        ->and((string) $page->querySelector('h2#suivante')?->textContent)->toStartWith('Ensuite');
    demandeDe($source, $envoyee);
    expect($ligne($lire()))->toBe('Il en reste 2 · Voir la suivante');
    $source !== 'rubriques' || expect($ligne($lire(['statut' => 'tous'])))->toBe('Il en reste 2 · Voir la suivante');
})->with('quatre écrans');

test('le mot de la direction qu’on vient de publier se lit en entier', function () {
    $mot = "Nos cours du soir sont pensés pour les personnes qui travaillent la journée.\nPassez nous voir avant de vous inscrire.";
    $item = rubriqueATraiter('acceptee', ['payload' => ['avant' => null, 'apres' => ['statement_body' => $mot, 'statement_stated_on' => '2026-12-01']]]);
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.rubriques.index'))->getContent(), LIBXML_NOERROR);
    $retour = appuyer($agent, $page, 'Publier')->assertSessionHasNoErrors()->headers->get('Location');
    $page = HTMLDocument::createFromString($this->get($retour)->assertOk()->getContent(), LIBXML_NOERROR);
    $lu = array_map(fn ($p): string => $p->textContent, iterator_to_array($page->querySelectorAll('.demande-traitee #demande-'.$item->id.' > p')));
    expect($lu)->toContain($mot);
});

test('les filtres des rubriques sont repliés, et celui des refus dit « Refusées par l’école »', function () {
    $refusee = ecriteParNtanova('rubriques', 'refusee', ['confirmation_due_at' => now()->addDays(3)]);
    $attendue = rubriqueATraiter('a_confirmer');
    $agent = agentInterne('fondateur');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.rubriques.index'))->getContent(), LIBXML_NOERROR);
    $repli = $page->querySelector('main details.filtres-replies');
    expect($repli)->not->toBeNull()->and($repli->hasAttribute('open'))->toBeFalse()->and($repli->querySelector('form select[name=statut]'))->not->toBeNull()
        ->and(trim((string) $repli->querySelector('option[value=refusees]')?->textContent))->toBe('Refusées par l’école');
    $page = HTMLDocument::createFromString($this->get(route('admin.rubriques.index', ['statut' => 'refusees']))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->getElementById('demande-'.$refusee->id))->not->toBeNull()->and($page->getElementById('demande-'.$attendue->id))->toBeNull()
        ->and((string) $page->querySelector('.filtres-replies > summary')->textContent)->toContain('Refusées par l’école');
});
