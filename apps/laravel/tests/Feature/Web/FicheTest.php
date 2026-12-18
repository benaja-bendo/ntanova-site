<?php

declare(strict_types=1);

it('ferme les exemples hors de la pile locale', function () {
    $this->app->detectEnvironment(fn () => 'production');

    $this->get('/ecoles/')->assertNotFound()->assertDontSee('Groupe scolaire');
    $this->get('/api/v1/ecoles/158427')->assertNotFound()->assertDontSee('Groupe scolaire');
});

it('mène du numéro seul à la fiche, par un renvoi définitif', function () {
    $this->get('/ecoles/158427/')->assertStatus(301)
        ->assertRedirect('/ecoles/groupe-scolaire-exemple-158427/');

    $this->get('/ecoles/autre-158427/')->assertNotFound();
    $this->get('/ecoles/000000/')->assertNotFound();
});

it('rend la fiche sans session ni cookie, et hors des moteurs de recherche', function () {
    $this->get('/ecoles/groupe-scolaire-exemple-904316/')->assertOk()
        ->assertSee('Campus de Mongo-Mpoukou')
        ->assertSee('Maternelle · Primaire')
        ->assertSee('Non renseignés')
        ->assertHeaderMissing('Set-Cookie')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});
