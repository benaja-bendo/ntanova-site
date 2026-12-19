<?php

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/** @return list<string> */
function clesDe(string $fichier): array
{
    return array_keys(Arr::dot(Arr::except(require $fichier, ['custom', 'attributes'])));
}

it('dit en français chaque message de validation et de pagination du cadriciel', function (string $nom) {
    $anglais = base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/'.$nom.'.php');

    expect(array_values(array_diff(clesDe($anglais), clesDe(lang_path('fr/'.$nom.'.php')))))->toBe([]);
})->with(['validation', 'pagination']);

it('nomme le champ en français quand une décision demande un motif', function () {
    app()->setLocale('fr');
    $verification = Validator::make(['geste' => 'retirer'], ['motif' => 'required_if:geste,retirer']);

    expect($verification->errors()->first('motif'))->toBe('Le champ motif est obligatoire pour cette décision.');
});

it('pagine en français', function () {
    app()->setLocale('fr');
    $pages = (new LengthAwarePaginator([1], 30, 24, 1, ['path' => '/ecoles']))->links()->toHtml();

    expect($pages)->toContain('Suivant', 'résultats')->not->toContain('Showing', 'results', 'Next');
});

it('démarre en français avec le réglage d’exemple', function () {
    expect(file_get_contents(base_path('.env.example')))->toContain("\nAPP_LOCALE=fr\n");
});
