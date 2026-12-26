<?php

use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;

require_once __DIR__.'/../Admin/demandes.php';

beforeEach(fn () => $this->seed(RoleSeeder::class));

/** Les quatre demandes, l'écran de chacune, et son nom chez nous pour « à relire » puis « à publier ». */
dataset('quatre demandes', [
    'une rubrique' => ['rubriques', 'envoyee', 'acceptee', 'admin.rubriques.index'],
    'une formation' => ['formations', 'envoyee', 'acceptee', 'admin.formations.site'],
    'des horaires' => ['horaires', 'envoyee', 'acceptee', 'admin.relecture'],
    'une autorisation' => ['accords', 'soumis', 'verifie', 'admin.accords'],
]);

/** L'écran de cette demande, puis « À traiter » : les deux endroits où elle se décide. */
function deuxEcrans(string $ecran, string $cle, object $item): array
{
    $agent = agentInterne('fondateur');
    $lire = fn (string $url): HTMLDocument => HTMLDocument::createFromString(ouvrirEnInterne($agent, $url)->assertOk()->getContent(), LIBXML_NOERROR);

    return [$lire(route($ecran, $ecran === 'admin.formations.site' ? $item->campus_id : [])), accueil($agent, ['demande' => $cle])];
}

/** @return list<string> */
function boutonsDe(HTMLDocument $page, string $id): array
{
    $demande = $page->getElementById('demande-'.$id);
    expect($demande)->not->toBeNull();

    return array_values(array_map(fn ($bouton): string => trim((string) $bouton->textContent), iterator_to_array($demande->querySelectorAll('button'))));
}

test('les quatre demandes disent les mêmes mots pour les mêmes gestes', function (string $source, string $envoyee, string $acceptee, string $ecran) {
    [$cle, $item] = demandeDe($source, $envoyee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        expect($page->querySelector('main')->textContent)->toContain('Accepter', 'Refuser')
            ->not->toContain('Approuver')->not->toContain('Accepter la proposition')->not->toContain('cette version')->not->toContain('Valider la vérification')->not->toContain('avec ce motif');
    }
    [$cle, $item] = demandeDe($source, $acceptee);
    foreach (deuxEcrans($ecran, $cle, $item) as $page) {
        $publier = array_filter(iterator_to_array($page->querySelectorAll('main button')), fn ($bouton): bool => str_starts_with(trim((string) $bouton->textContent), 'Publier'));
        expect(array_values(array_unique(array_map(fn ($bouton): string => trim((string) $bouton->textContent), $publier))))->toBe(['Publier']);
    }
})->with('quatre demandes');

test('qui n’a pas le droit de publier ne voit pas « Publier »', function (string $source, string $envoyee, string $acceptee) {
    [$cle] = demandeDe($source, $acceptee);
    $page = accueil(agentInterne('decideur'), ['demande' => $cle]);
    expect(array_filter(iterator_to_array($page->querySelectorAll('main button')), fn ($bouton): bool => trim((string) $bouton->textContent) === 'Publier'))->toBe([]);
})->with('quatre demandes');
