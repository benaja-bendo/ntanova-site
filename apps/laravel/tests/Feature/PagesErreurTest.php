<?php

use Illuminate\Support\Facades\Route;

it('dit en français, avec un retour vers les écoles, pourquoi une page ne s’ouvre pas', function (int $code, string $titre) {
    Route::middleware('web')->get('/_essai-erreur', fn () => abort($code));

    $this->get('/_essai-erreur')
        ->assertStatus($code)
        ->assertSee('<html lang="fr">', false)
        ->assertSee($titre)
        ->assertSee('Voir les écoles');
})->with([
    [403, 'Accès refusé'],
    [404, 'Page introuvable'],
    [409, 'La page a changé entre-temps'],
    [419, 'La page a expiré'],
    [429, 'Trop de demandes'],
    [500, 'Un problème est survenu'],
    [503, 'Un problème est survenu'],
]);
