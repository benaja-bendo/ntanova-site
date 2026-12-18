<?php

declare(strict_types=1);

use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('ne divulgue aucun détail sur la santé du serveur', function () {
    $this->get('/up')->assertNoContent()->assertHeaderMissing('Set-Cookie');
});

it('lit une fiche de façon anonyme, fermée aux autres origines', function () {
    $reponse = $this->withHeader('Origin', 'https://exemple.invalid')
        ->get('/api/v1/ecoles/158427')->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Set-Cookie')
        ->assertJsonPath('data.numero', '158427')
        ->assertJsonPath('data.chemin', '/ecoles/groupe-scolaire-exemple-158427/')
        ->assertJsonPath('data.niveaux', ['maternelle', 'primaire', 'college', 'lycee'])
        ->assertJsonPath('data.horaires', ['matin']);

    expect(Str::isUuid($reponse->headers->get('X-Request-Id')))->toBeTrue()
        ->and($reponse->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    Http::assertNothingSent();
});

it('répond aux erreurs sans saisie ni trace', function () {
    foreach (['000000', '1584277', 'essai-inconnu'] as $numero) {
        $this->get('/api/v1/ecoles/'.$numero)->assertNotFound()
            ->assertHeader('X-Request-Id')->assertExactJson(['erreur' => 'introuvable']);
    }

    $this->postJson('/api/v1/ecoles/158427', ['nom' => 'exemple'])
        ->assertMethodNotAllowed()->assertHeader('Allow', 'GET, HEAD')
        ->assertExactJson(['erreur' => 'methode_refusee']);
});

it('ne fait pas passer une panne pour une fiche absente', function () {
    $this->mock(CataloguePublic::class)->shouldReceive('parNumero')
        ->once()->andThrow(new RuntimeException('Détail interne'));

    $this->get('/api/v1/ecoles/158427')->assertServerError()
        ->assertExactJson(['erreur' => 'indisponible']);
});
