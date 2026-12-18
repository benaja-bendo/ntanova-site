<?php

declare(strict_types=1);

// Mentions légales, portées de src/pages/mentions-legales.astro : texte, liens et réglages du site Astro, sans script ni session.

it('rend la page sans session, sans cookie et sans script', function () {
    $reponse = $this->get('/mentions-legales/')->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('<title>Mentions légales · NTanova</title>', false)
        ->assertSee('<link rel="canonical" href="https://ntanova.com/mentions-legales/">', false)
        ->assertSee('<meta property="og:type" content="website">', false)
        ->assertSee('<h1>Mentions légales</h1>', false);

    expect((string) $reponse->getContent())->not->toContain('<script');
});

it('renvoie l’adresse sans barre finale, et refuse une sous-page', function () {
    $this->get('/mentions-legales')->assertStatus(301)->assertRedirect('/mentions-legales/');
    $this->get('/mentions-legales/autre/')->assertNotFound();
});

it('dit « à compléter » sans responsable ni adresse, et ne les invente pas', function () {
    config(['ntanova.responsable' => '', 'ntanova.contact_email' => '']);

    $this->get('/mentions-legales/')->assertOk()
        ->assertSee('<span class="a-completer">[nom du responsable]</span>', false)
        ->assertSee('<span class="a-completer">[adresse électronique]</span>', false)
        ->assertDontSee('class="contact-ntanova"', false)
        ->assertDontSee('mailto:', false);
});

it('nomme le responsable et l’adresse de la configuration', function () {
    config(['ntanova.responsable' => 'Personne Fictive', 'ntanova.contact_email' => 'contact@exemple.test']);

    $this->get('/mentions-legales/')->assertOk()
        ->assertSee('<li>Responsable de la publication&nbsp;: Personne Fictive</li>', false)
        ->assertSee('<p class="contact-ntanova"><b>Responsable&nbsp;:</b> Personne Fictive · <b>Contact&nbsp;:</b> <a href="mailto:contact@exemple.test">contact@exemple.test</a></p>', false)
        ->assertDontSee('a-completer', false);
});

it('mène à Contact, même formulaires fermés, et aux pages de confiance', function () {
    config(['ntanova.formulaires_ouverts' => false]);

    $this->get('/mentions-legales/')->assertOk()
        ->assertSee('<a class="bouton contact-whatsapp" href="/contact/?depuis=direct">Écrire à NTanova</a>', false)
        ->assertSee('href="/donnees/#conditions"', false)
        ->assertSee('href="/confidentialite/"', false)
        ->assertSee('href="/methode/"', false)
        ->assertSee('href="https://www.openstreetmap.org/copyright"', false);
});

it('pose les styles de la page avant le socle, dans l’ordre d’Astro', function () {
    $html = (string) $this->withVite()->get('/mentions-legales/')->getContent();

    expect(strpos($html, 'resources/css/pages/texte.css') ?: strpos($html, '/texte-'))->toBeLessThan(strpos($html, 'resources/css/app.css') ?: strpos($html, '/app-'));
})->skip(fn () => ! is_file(public_path('build/manifest.json')), 'Feuilles non construites.');

it('mène aux mentions légales par leur route, depuis le pied de chaque page', function () {
    expect(route('mentions-legales', absolute: false))->toBe('/mentions-legales/');
    $this->get('/')->assertSee('<li><a href="/mentions-legales/">Mentions légales</a></li>', false);
});
