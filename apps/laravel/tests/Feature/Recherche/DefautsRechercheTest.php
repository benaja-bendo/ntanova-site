<?php

use Dom\HTMLDocument;
use Tests\Fixtures\JeuRecherche;

/*
 * U00a : les quatre défauts de la recherche publique constatés sur le site Astro le 20/12/2026, et ce que Laravel doit faire.
 *
 * Les tests sans `skip` décrivent ce que Laravel fait déjà. Les autres disent la cible et attendent le lot U04a (cycles et
 * formations repris en U02b). Pour les lancer quand même : `CIBLE_U04A=1 php artisan test --filter=DefautsRecherche`.
 *
 * Repères attendus de la page, au-delà de l'existant : un résultat proche mais différent (la licence bilingue) se range dans
 * un élément `[data-autres-resultats]` ; une proposition qui retire un mot est un lien qui nomme ce mot.
 */

const U00A_MOTS_VIDES = ['de', 'du', 'des', 'd', 'la', 'le', 'les', 'l', 'a', 'au', 'aux', 'en', 'et'];

$enAttente = ! getenv('CIBLE_U04A');

beforeEach(function () {
    $this->jeu = JeuRecherche::creer();
});

/** La page des écoles pour ces paramètres d'adresse. */
function u00aPage(array $parametres): HTMLDocument
{
    $reponse = test()->get(route('annuaire').'/?'.http_build_query($parametres))->assertOk();

    return HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR);
}

/**
 * Les identifiants du jeu des fiches en lien sur la page, triés : les résultats, ou les « autres résultats ».
 *
 * @return list<string>
 */
function u00aSites(HTMLDocument $page, bool $autres = false): array
{
    $trouves = [];
    foreach ($page->querySelectorAll('a[href]') as $lien) {
        if (preg_match('#/ecoles/[a-z0-9-]+-([1-9][0-9]{5})/$#', $lien->getAttribute('href'), $m)
            && ($lien->closest('[data-autres-resultats]') !== null) === $autres) {
            $trouves[] = test()->jeu->cle($m[1]);
        }
    }
    sort($trouves);

    return array_values(array_unique($trouves));
}

function u00aChamp(HTMLDocument $page): string
{
    return $page->querySelector('input[name="q"]')->getAttribute('value') ?? '';
}

/**
 * Les liens de la page qui relancent une recherche : leur `q` et leurs mots affichés.
 *
 * @return list<array{q: string, texte: string, href: string}>
 */
function u00aPropositions(HTMLDocument $page): array
{
    $propositions = [];
    foreach ($page->querySelectorAll('a[href]') as $lien) {
        parse_str((string) parse_url($lien->getAttribute('href'), PHP_URL_QUERY), $parametres);
        if (($parametres['q'] ?? '') !== '') {
            $propositions[] = ['q' => $parametres['q'], 'texte' => $lien->textContent, 'href' => $lien->getAttribute('href')];
        }
    }

    return $propositions;
}

test('le jeu U00a se sème : chacun de ses sites est dans l’annuaire', function () {
    $attendus = array_keys($this->jeu->sites);
    sort($attendus);

    expect(u00aSites(u00aPage([])))->toBe($attendus);
});

test('défaut 1 : le mot « primaire » et le niveau Primaire trouvent les mêmes sites, cycle seul compris', function () {
    $attendus = $this->jeu->attendus['primaire_a_tie_tie'];

    expect(u00aSites(u00aPage(['q' => 'primaire', 'ou' => 'Tié-Tié'])))->toBe($attendus)
        ->and(u00aSites(u00aPage(['niveau' => 'P', 'ou' => 'Tié-Tié'])))->toBe($attendus)
        ->and(u00aSites(u00aPage(['q' => 'primaire'])))->toBe($this->jeu->attendus['primaire']);
})->skip($enAttente, 'U04a (cycles repris en U02b) : Laravel ne lit ni les cycles, ni `ou`, ni `niveau`.');

test('défaut 2 : le champ reprend la requête de l’adresse', function () {
    expect(u00aChamp(u00aPage(['q' => 'anglais soir'])))->toBe('anglais soir');
});

test('défaut 2 : une proposition nomme le mot retiré, et la suivre accorde l’adresse, le champ et les résultats', function () {
    // « matin » et non « soir » : aucun cours du jeu n'est le matin, la recherche reste vide une fois les moments compris.
    $vide = u00aPage(['q' => 'anglais matin']);
    expect(u00aSites($vide))->toBe([]);

    $proposition = collect(u00aPropositions($vide))->firstWhere('q', 'anglais');
    expect($proposition)->not->toBeNull()
        ->and($proposition['texte'])->toContain('matin');

    $suite = HTMLDocument::createFromString($this->get($proposition['href'])->assertOk()->getContent(), LIBXML_NOERROR);
    expect(u00aChamp($suite))->toBe('anglais')
        ->and(u00aSites($suite))->toBe($this->jeu->attendus['cours_d_anglais']);
})->skip($enAttente, 'U04a (formations reprises en U02b) : Laravel ne propose rien sur un résultat vide.');

test('défaut 2 : « anglais soir » lie la matière et le moment à la même formation', function () {
    // Les Manguiers ont de l'anglais le jour et un autre cours le soir : ils ne répondent pas.
    $page = u00aPage(['q' => 'anglais soir']);

    expect(u00aSites($page))->toBe($this->jeu->attendus['anglais_le_soir'])
        ->and(u00aChamp($page))->toBe('anglais soir');
})->skip($enAttente, 'U04a (formations et rythmes repris en U02b) : Laravel ne lit aucune formation.');

test('défaut 3 : « cours du soir » est lu comme un moment, sans proposition tirée d’un mot vide', function () {
    expect(u00aSites(u00aPage(['q' => 'cours du soir'])))->toBe($this->jeu->attendus['cours_du_soir']);

    $vide = u00aPage(['q' => 'cours du matin']);
    expect(u00aSites($vide))->toBe([]);
    foreach (u00aPropositions($vide) as $proposition) {
        expect(array_diff(explode(' ', $proposition['q']), U00A_MOTS_VIDES))->not->toBeEmpty();
    }
})->skip($enAttente, 'U04a (formations et rythmes repris en U02b) : Laravel ne reconnaît pas « cours du soir ».');

test('défaut 4 : sans JavaScript, la première réponse respecte une recherche par nom', function () {
    $page = u00aPage(['q' => 'tourterelles']);

    expect(u00aSites($page))->toBe(['tourterelles'])
        ->and(trim($page->querySelector('.resultats h2')->textContent))->toStartWith('1 ');
});

test('défaut 4 : la première réponse à « anglais » annonce les cours d’anglais, la licence bilingue à part', function () {
    $page = u00aPage(['q' => 'anglais']);

    expect(u00aSites($page))->toBe($this->jeu->attendus['cours_d_anglais'])
        ->and(u00aSites($page, autres: true))->toBe($this->jeu->attendus['cours_d_anglais_autres_resultats'])
        ->and(trim($page->querySelector('.resultats h2')->textContent))->toStartWith('3 ');
})->skip($enAttente, 'U04a (formations reprises en U02b) : Laravel ne cherche que les noms et les lieux.');

test('les contraintes ne passent pas d’un site à son homonyme', function () {
    expect(u00aSites(u00aPage(['q' => 'anglais', 'ou' => 'Ouenzé'])))->toBe($this->jeu->attendus['cours_d_anglais_a_ouenze'])
        ->and(u00aSites(u00aPage(['q' => 'anglais', 'ou' => 'Tié-Tié'])))->toBe([]);
})->skip($enAttente, 'U04a (formations reprises en U02b) : Laravel ne lit ni les formations ni `ou`.');
