<?php

declare(strict_types=1);

use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Tests\Support\PileJetable;

/*
 * Lot 10 bis : les six comptes de la recette à la main, contre la vraie pile éphémère. Chacun se connecte par
 * l'écran de Laravel et lit sur « Mes accès » ce que la base dit de lui. Les mots de passe sont ceux que le script a
 * tirés pour la pile (`identifiants-recette.json`), jamais changés ici. Sans `NTANOVA_RECETTE_JETON`, sautés.
 */

beforeEach(function () {
    if (! PileJetable::disponible()) {
        $this->markTestSkipped('Pile éphémère absente : node outils/recette/donnees-laravel.mjs --garder');
    }
    PileJetable::brancher();
});

function connecter(object $test, string $personne): void
{
    $test->post('/connexion', ['courriel' => "{$personne}@recette.invalid", 'mot_de_passe' => PileJetable::motDePasseDe($personne)])
        ->assertRedirectToRoute('compte');
}

it('montre à chacun ses accès, tels que la base les donne', function (string $personne, array $vus, array $absents) {
    connecter($this, $personne);

    $page = $this->get('/compte/acces')->assertOk();
    foreach ($vus as $texte) {
        $page->assertSeeText($texte);
    }
    foreach ($absents as $texte) {
        $page->assertDontSeeText($texte);
    }
})->with([
    'Rémi, relais' => ['remi', ['Relais actif', 'Aucun'], ['Pas relais actif', 'Responsable', 'Ouverte']],
    'Rose, deux fonctions dans deux écoles' => ['rose', [
        '[Exemple] École des Palmiers · exemple-ecole-des-palmiers : Responsable', '[Exemple] Lycée les Manguiers · Mpita : Tient la page',
    ], ['tout l’établissement', 'Ouverte']],
    'Paul, responsable d’établissement' => ['paul', ['[Exemple] Lycée les Manguiers · tout l’établissement : Responsable'], ['Mpita', 'Palmiers']],
    'Théo, droits limités à un site' => ['theo', ['[Exemple] Lycée les Manguiers · Centre : Tient la page'], ['Responsable', 'Mpita']],
    'Nina, sans mandat' => ['nina', ['Pas relais actif', 'Aucun'], ['Tient la page', 'Responsable', 'Ouverte']],
]);

it('ouvre l’administration à Ada après le code seulement, sans affaiblir le second facteur', function () {
    connecter($this, 'ada');
    $this->get('/compte/acces')->assertSeeText('Fermée tant que le code de vérification n’est pas saisi');

    // Ada a deux appareils (tous les jours et secours) : la page les propose, le code va à celui de tous les jours.
    $page = (string) $this->get('/connexion/code')->assertSeeText('Avec quel appareil ?')->assertSeeText('secours')->getContent();
    preg_match('/value="([^"]+)"[^>]*>\s*quotidien/', $page, $quotidien);
    $envoyer = fn () => $this->post('/connexion/code', [
        'facteur' => $quotidien[1] ?? '',
        'code' => PileJetable::codeTotp(PileJetable::secretTotpDe('ada')),
    ]);
    // Un code déjà servi peut être refusé : celui de la période suivante, si besoin.
    $reponse = $envoyer();
    if (session()->has('errors')) {
        sleep(30 - time() % 30 + 1);
        $reponse = $envoyer();
    }
    $reponse->assertRedirectToRoute('compte');

    $this->get('/compte/acces')->assertSeeText('Ouverte');
    $this->get('/compte')->assertSeeText('Mot de passe et code à usage unique');
});

it('affiche une page privée simple en deux appels réels à la pile', function () {
    connecter($this, 'rose');
    $appels = [];
    Event::listen(RequestSending::class, function (RequestSending $e) use (&$appels) {
        $appels[] = $e->request->method().' '.parse_url($e->request->url(), PHP_URL_PATH);
    });

    $this->get('/compte')->assertOk();

    expect($appels)->toBe(['GET /auth/v1/user', 'GET /rest/v1/profiles']);
});
