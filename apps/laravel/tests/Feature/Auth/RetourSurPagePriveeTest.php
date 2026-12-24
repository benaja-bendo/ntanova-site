<?php

use Illuminate\Routing\Middleware\ThrottleRequests;

/*
 * Au retour sur un onglet, le navigateur redemande la page en HEAD avant de la montrer (resources/js/app.js).
 * Une réponse différente de la visite recharge la page et efface la saisie en cours.
 */
test('chaque page privée, école et administration, répond à la vérification comme à la visite', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    $pages = pagesPrivees();
    $ecarts = [];
    foreach ($pages as ['nom' => $nom, 'adresse' => $adresse, 'personne' => $personne, 'interne' => $interne]) {
        $this->actingAs($personne)->withSession($interne ? preuveDeSecondFacteur($personne) : []);
        $visite = $this->get($adresse)->getStatusCode();
        $verification = $this->head($adresse, ['Accept' => 'application/json', 'X-CSRF-TOKEN' => 'preuve'])->getStatusCode();
        // Une ancienne adresse redirige vers la nouvelle, dans les deux cas.
        if (! in_array($visite, [200, 302], true) || $verification !== $visite) {
            $ecarts[] = "{$nom} : visite {$visite}, vérification {$verification}";
        }
    }
    expect($ecarts)->toBe([])->and(count(array_unique(array_column($pages, 'nom'))))->toBeGreaterThan(70);
});
