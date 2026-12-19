<?php

beforeEach(function () {
    config([
        'app.url' => 'https://ntanova.test',
        'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
    ]);
});

it('refuse une origine inconnue avant même la route de santé', function (string $url) {
    $this->get($url)->assertStatus(421)->assertHeaderMissing('Location');
})->with([
    'hôte inconnu' => 'https://inconnu.ntanova.test/up',
    'port inconnu' => 'https://ntanova.test:8443/up',
    'protocole différent' => 'http://ntanova.test/up',
]);

it('refuse une écriture provenant d’un autre espace du même site', function () {
    $this->withHeader('Origin', 'https://ecole.ntanova.test')->post('https://ntanova.test/logout')
        ->assertForbidden()->assertHeaderMissing('Location');
});

it('ne sert aucun objet brut du disque privé', function () {
    $this->get('https://ntanova.test/storage/releves/photo.jpeg')->assertNotFound();
});
