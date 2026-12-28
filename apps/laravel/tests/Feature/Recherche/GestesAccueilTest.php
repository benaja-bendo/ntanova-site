<?php

use App\Enums\Publication;
use App\Models\Campus;
use Dom\HTMLDocument;

function ecoleDAccueil(int $numero, string $ville, string $cycle = 'primaire', bool $publiee = true): Campus
{
    $fabrique = Campus::factory();
    $site = ($publiee ? $fabrique->publiee() : $fabrique)->create(['public_number' => $numero, 'public_slug' => 'accueil-'.$numero,
        'city' => $ville, 'district' => null, 'neighbourhood' => null, 'publication' => $publiee ? Publication::Publiee : Publication::Brouillon]);
    $site->cycles()->create(['cycle' => $cycle]);

    return $site;
}

it('porte les quatre dessins dans la page, avec leurs sept pièces mobiles, sans changer les liens', function () {
    $page = HTMLDocument::createFromString($this->get('/')->assertOk()->getContent(), LIBXML_NOERROR);
    $liens = $page->querySelectorAll('.pistes a');
    expect($liens)->toHaveCount(4);
    foreach ($liens as $lien) {
        expect($lien->getAttribute('href'))->toStartWith('/')
            ->and($lien->querySelector('svg.dessin[aria-hidden="true"] [data-geste]'))->not->toBeNull();
    }
    expect($page->querySelectorAll('.pistes [data-geste]'))->toHaveCount(7)
        ->and($page->querySelectorAll('.pistes img'))->toHaveCount(0);
});

it('tire ses idées des domaines de l’orientation, chacune vers une page qui répond même sans offre', function () {
    $page = HTMLDocument::createFromString($this->get('/')->assertOk()->getContent(), LIBXML_NOERROR);
    $idees = json_decode($page->querySelector('#idee')->getAttribute('data-idees'), true);
    expect($idees)->toHaveCount(count(config('orientation.idees')));
    foreach ($idees as $idee) {
        expect(config('orientation.domaines'))->toContain($idee['titre']);
        $this->get($idee['lien'])->assertOk()->assertSeeText($idee['titre']);
    }
});

it('compte par ville les sites publiés qui répondent aux mots, comme la liste qu’ouvre le lien', function () {
    ecoleDAccueil(742001, 'Brazzaville');
    ecoleDAccueil(742002, 'Brazzaville');
    ecoleDAccueil(742003, 'Kintélé');
    ecoleDAccueil(742004, 'Brazzaville', 'lycee');
    ecoleDAccueil(742005, 'Brazzaville', publiee: false);

    // « primare » : la faute de frappe est corrigée comme dans la liste.
    foreach (['primaire', 'primare'] as $mots) {
        $this->getJson('/villes.json?q='.$mots)->assertOk()->assertHeader('X-Robots-Tag', 'noindex')
            ->assertExactJson(['villes' => ['brazzaville' => 2, 'kintele' => 1]]);
    }
    $this->get('/ecoles/?q=primaire&ville=Brazzaville')->assertOk()->assertSeeText('2 résultats');

    // Les clés sont celles que portent la liste et le dessin de l’accueil.
    $this->get('/')->assertSee('data-cle="kintele"', false)->assertSee('data-cle="brazzaville"', false);
});

it('répond un objet vide quand rien n’est cherché ou trouvé', function (string $requete) {
    ecoleDAccueil(742001, 'Brazzaville');
    expect($this->get('/villes.json'.$requete)->assertOk()->getContent())->toBe('{"villes":{}}');
})->with(['', '?q=', '?q=zzzzzz']);

it('refuse des mots mal formés', function (string $requete) {
    $this->getJson('/villes.json?'.$requete)->assertBadRequest();
})->with(['q[]=a', 'q='.str_repeat('a', 101)]);

it('écrit toutes les villes publiées dans la page, huit visibles au repos, pour que le filtre atteigne les suivantes', function () {
    // Huit villes de deux sites, puis une neuvième d’un seul site, sans position, seule à proposer le lycée.
    $rang = 0;
    foreach (range('A', 'H') as $lettre) {
        ecoleDAccueil(743000 + ++$rang, 'Ville '.$lettre);
        ecoleDAccueil(743000 + ++$rang, 'Ville '.$lettre);
    }
    ecoleDAccueil(743099, 'Ville Z', 'lycee');

    $page = HTMLDocument::createFromString($this->get('/')->assertOk()->getContent(), LIBXML_NOERROR);
    $lignes = $page->querySelectorAll('.lieux a');
    expect($lignes)->toHaveCount(9)
        ->and($page->querySelectorAll('.lieux a:not([hidden])'))->toHaveCount(8);
    $neuvieme = $page->querySelector('.lieux a[data-cle="ville z"]');
    expect($neuvieme?->hasAttribute('hidden'))->toBeTrue()
        ->and($neuvieme->getAttribute('href'))->toBe('/ecoles/ville-z/');

    $this->getJson('/villes.json?q=lycee')->assertExactJson(['villes' => ['ville z' => 1]]);
    $this->get('/ecoles/?q=lycee&ville=Ville+Z')->assertOk()->assertSeeText('1 résultat');
});
