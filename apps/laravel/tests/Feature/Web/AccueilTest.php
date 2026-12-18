<?php

declare(strict_types=1);

use App\View\Composers\GabaritPublic;

// L'accueil porté d'Astro : rendu sans script, sans session, avec les liens, métadonnées et portes du site public.

it('rend l’accueil sans session, sans cookie et sans script d’application', function () {
    $reponse = $this->get('/')->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    $html = (string) $reponse->getContent();
    // Le seul <script> est la donnée structurée pour les moteurs : aucun code ne s'exécute.
    expect(substr_count($html, '<script'))->toBe(1)
        ->and($html)->toContain('<script type="application/ld+json">{"@context":"https://schema.org","@type":"WebSite"');
});

it('porte le titre, la description, l’adresse canonique et l’aperçu du site Astro', function () {
    $this->get('/')->assertOk()
        ->assertSee('<title>NTanova · Des repères pour choisir une école au Congo-Brazzaville</title>', false)
        ->assertSee('<link rel="canonical" href="https://ntanova.com/">', false)
        ->assertSee('<meta property="og:url" content="https://ntanova.com/">', false)
        ->assertSee('<meta property="og:type" content="website">', false)
        ->assertSee('<meta property="og:image" content="https://ntanova.com/partage/ntanova.png">', false)
        ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
        ->assertSee('"target":"https://ntanova.com/ecoles/?q={q}"', false);
});

it('mène aux pages portées par leur route, et aux autres à l’adresse du site Astro', function () {
    $this->get('/')->assertOk()
        ->assertSee('<a href="/ecoles/" aria-current="page">Trouver une école</a>', false)
        ->assertSee('action="/ecoles/"', false)
        ->assertSee('href="/ecoles/?autour=3"', false)
        ->assertSee('href="/ecoles/?niveau=M,P"', false)
        ->assertSee('href="/ecoles/?rythme=soir"', false)
        ->assertSee('href="/ecoles/pointe-noire/"', false)
        ->assertSee('Voir les 2 écoles')
        ->assertSee('href="/demo/fiche-ecole/"', false)
        ->assertSee('href="/methode/#m-mentions"', false)
        ->assertSee('href="/contact/?depuis=pied"', false)
        ->assertDontSee('niveau=S', false)
        ->assertDontSee('/ecoles/brazzaville/', false);
});

it('ouvre les portes WhatsApp avec le numéro du réglage, et les retire sans lui', function () {
    $this->get('/')->assertSee('href="https://wa.me/242000000000?text=Bonjour%20NTanova%2C%20une%20%C3%A9cole%20manque%20%3A%20"', false)
        ->assertSee('Mon compte');

    config(['ntanova.whatsapp' => '', 'ntanova.espace_ecole_ouvert' => false]);

    $this->get('/')->assertOk()
        ->assertDontSee('wa.me', false)
        ->assertDontSee('Une école manque')
        ->assertDontSee('Signaler une erreur')
        ->assertSee('href="/pour-les-ecoles/#referencer"', false)
        ->assertDontSee('Mon compte');
});

it('mène vers le formulaire de l’annuaire quand les formulaires sont ouverts', function () {
    config(['ntanova.formulaires_ouverts' => true]);

    $this->get('/')->assertOk()
        ->assertSee('href="/contribuer/?type=manque&amp;depuis=accueil"', false)
        ->assertSee('href="/contribuer/?type=erreur&amp;depuis=pied"', false);
});

it('sert les dessins et icônes du site Astro, sans copie qui dérive', function (string $fichier) {
    $laravel = public_path($fichier);
    expect(is_link($laravel))->toBeTrue()
        ->and(realpath($laravel))->toBe(realpath(base_path('../../public/'.$fichier)));
})->with(['dessins', 'favicon.ico', 'favicon-48.png', 'icone.svg', 'apple-touch-icon.png']);

it('garde la couleur de la barre du navigateur sur le jeton de l’en-tête', function () {
    $jetons = (string) file_get_contents(base_path('../../src/ui/jetons.css'));
    $valeur = function (string $nom) use ($jetons, &$valeur): string {
        preg_match('/--'.preg_quote($nom, '/').':\s*([^;]+);/', $jetons, $trouve);
        $brut = trim($trouve[1] ?? '');

        return preg_match('/^var\(--([\w-]+)\)$/', $brut, $renvoi) === 1 ? $valeur($renvoi[1]) : strtolower($brut);
    };

    expect($valeur('fond-entete'))->toBe(GabaritPublic::COULEUR_DE_LA_BARRE);
});
