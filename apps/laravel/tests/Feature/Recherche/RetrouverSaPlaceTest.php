<?php

use App\Models\Campus;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

function placePage(string $adresse, int $statut = 200): HTMLDocument
{
    return HTMLDocument::createFromString(test()->get($adresse)->assertStatus($statut)->getContent(), LIBXML_NOERROR);
}

/** @return list<string> les numéros des lignes, dans l’ordre de la page */
function placeNumeros(HTMLDocument $page): array
{
    return array_map(fn ($ligne) => $ligne->getAttribute('data-resultat'), iterator_to_array($page->querySelectorAll('[data-liste] [data-resultat]')));
}

/** @return array<string,string> les paramètres d’un lien */
function placeParametres(?string $adresse): array
{
    parse_str((string) parse_url((string) $adresse, PHP_URL_QUERY), $parametres);

    return $parametres;
}

function placeLien(HTMLDocument $page, string $selecteur): string
{
    return $page->querySelector($selecteur)?->getAttribute('href') ?? test()->fail('Lien absent : '.$selecteur);
}

/** Trente écoles primaires à Tié-Tié, dont six sans point ; un cours d’anglais à Brazzaville ; un site jamais publié. */
beforeEach(function () {
    foreach (range(1, 30) as $rang) {
        $site = Campus::factory()->publiee()->create(['public_number' => 910000 + $rang, 'public_slug' => 'ecole-'.$rang, 'city' => 'Pointe-Noire', 'district' => 'Tié-Tié',
            'neighbourhood' => null, 'landmark' => null, 'latitude' => $rang % 5 ? -4.79 - $rang / 1000 : null, 'longitude' => $rang % 5 ? 11.88 : null,
            'position_source' => $rang % 2 ? 'relais' : 'ecole']);
        $site->cycles()->create(['cycle' => 'primaire']);
        DB::table('campuses')->where('id', $site->id)->update(['updated_at' => now()->subMinutes($rang)]);
    }
    $langues = Campus::factory()->publiee()->create(['public_number' => 910100, 'public_slug' => 'langues', 'city' => 'Brazzaville', 'district' => 'Moungali', 'neighbourhood' => null, 'landmark' => null]);
    $langues->cycles()->create(['cycle' => 'autre_formation']);
    $langues->programs()->create(['cycle' => 'autre_formation', 'title' => 'Anglais débutants', 'schedules' => ['soir']]);
    Campus::factory()->brouillon()->create(['public_number' => 910200, 'public_slug' => 'jamais', 'city' => 'Pointe-Noire', 'district' => 'Tié-Tié']);
    $this->recherche = ['q' => 'Primaire', 'ou' => 'Tié-Tié', 'tri' => 'nom', 'niveau' => 'P'];
});

it('garde la page, le tri et les critères quand on passe de la liste à la carte, puis en revient', function () {
    $liste = placePage('/ecoles/?'.http_build_query($this->recherche + ['page' => 2]));
    $versCarte = placeLien($liste, '[data-vers-carte]');
    expect(placeParametres($versCarte))->toEqual($this->recherche + ['vue' => 'carte', 'page' => '2']);

    $carte = placePage($versCarte);
    expect(placeNumeros($carte))->toBe(placeNumeros($liste))->toHaveCount(12);
    $retour = placeLien($carte, '[data-vers-liste]');
    expect(placeParametres($retour))->toEqual($this->recherche + ['page' => '2'])
        ->and(placeNumeros(placePage($retour)))->toBe(placeNumeros($liste));
});

it('garde la sélection d’une vue à l’autre, puis l’abandonne dès qu’un critère, le tri ou la page change', function () {
    $adresse = '/ecoles/?'.http_build_query($this->recherche + ['page' => 2, 'vue' => 'carte', 'ecole' => '910014']);
    $carte = placePage($adresse);
    $versListe = placeLien($carte, '[data-vers-liste]');
    expect(placeParametres($versListe))->toMatchArray(['page' => '2', 'ecole' => '910014', 'vue' => 'liste'])->and($versListe)->toEndWith('#site-910014');
    $liste = placePage($versListe);
    expect($liste->querySelector('[data-exploration]'))->toBeNull()
        ->and(placeParametres(placeLien($liste, '[data-vers-carte]')))->toMatchArray(['page' => '2', 'ecole' => '910014', 'vue' => 'carte']);

    foreach (['.criteres-actifs a', '.tri a:not([aria-current])', '.pagination a[rel=next]'] as $selecteur) {
        $parametres = placeParametres(placeLien($carte, $selecteur));
        expect($parametres)->not->toHaveKey('ecole')->toHaveKey('vue', 'carte')
            ->and($parametres['page'] ?? '1')->toBe($selecteur === '.pagination a[rel=next]' ? '3' : '1');
    }
    // Le formulaire repart lui aussi de la première page, sans la sélection, et garde la vue et le tri.
    $noms = array_map(fn ($champ) => $champ->getAttribute('name'), iterator_to_array($carte->querySelectorAll('#recherche [name], [form=recherche][name]')));
    expect($noms)->not->toContain('page')->not->toContain('ecole')->toContain('vue')->toContain('tri');
});

it('montre les mêmes sites, une seule fois et dans le même ordre, sur toutes les pages et sur la carte', function () {
    $recherche = http_build_query(array_diff_key($this->recherche, ['tri' => '']));
    $pages = [];
    foreach ([1, 2, 3] as $page) {
        array_push($pages, ...placeNumeros(placePage('/ecoles/?'.$recherche.'&page='.$page)));
    }
    $carte = $this->getJson('/carte/ecoles.geojson?'.$recherche)->assertOk()->assertJsonPath('total', 30)->json();
    $situes = array_map(fn ($point) => (string) $point['id'], $carte['features']);
    $sansPoint = array_map(fn ($site) => (string) $site['id'], $carte['horsCarte']);

    expect($pages)->toHaveCount(30)->and(array_unique($pages))->toHaveCount(30)
        ->and($situes)->toHaveCount(24)->and($sansPoint)->toHaveCount(6)
        ->and(array_values(array_diff($pages, $sansPoint)))->toBe($situes)
        ->and(array_values(array_diff($pages, $situes)))->toBe($sansPoint);
    // Chaque point sait à quelle page de la liste se trouve sa ligne.
    foreach ([...array_column($carte['features'], 'properties'), ...$carte['horsCarte']] as $site) {
        expect($site['page'])->toBe(intdiv((int) array_search((string) $site['id'], $pages, true), 12) + 1);
    }
});

it('ouvre une fiche, situe un site et choisit un cours par trois liens indépendants', function () {
    $page = placePage('/ecoles/?'.http_build_query($this->recherche + ['page' => 1]));
    foreach ($page->querySelectorAll('[data-liste] [data-resultat]') as $ligne) {
        $numero = $ligne->getAttribute('data-resultat');
        expect($ligne->querySelectorAll('h3 a'))->toHaveCount(1)->and($ligne->querySelectorAll('a a, a button, button a'))->toHaveCount(0)
            ->and($ligne->querySelector('.cours-public')?->getAttribute('href'))->toEndWith('?classe=primaire');
        $situer = $ligne->querySelector('[data-situer]');
        $sansPoint = (int) $numero % 5 === 0;
        expect($situer === null)->toBe($sansPoint)
            // Au retour de sa fiche, une école sans point se retrouve sur sa ligne et non sur la carte.
            ->and($ligne->hasAttribute('data-sans-point'))->toBe($sansPoint)
            ->and(str_contains($ligne->textContent, 'Adresse à préciser'))->toBe($sansPoint)
            ->and(str_contains($ligne->textContent, 'Repère approximatif'))->toBe(! $sansPoint && (int) $numero % 2 === 0)
            ->and(str_contains($ligne->textContent, 'Position relevée sur place'))->toBe(! $sansPoint && (int) $numero % 2 === 1);
        if ($situer) {
            expect(placeParametres($situer->getAttribute('href')))->toMatchArray(['ecole' => $numero, 'vue' => 'carte', 'tri' => 'nom', 'q' => 'Primaire']);
        }
    }
});

it('garde les fiches quand aucun site n’a de point', function () {
    DB::table('campuses')->update(['latitude' => null, 'longitude' => null]);
    expect(placeNumeros(placePage('/ecoles/?vue=carte&ou=Ti%C3%A9-Ti%C3%A9')))->toHaveCount(12);
    $this->getJson('/carte/ecoles.geojson?ou=Ti%C3%A9-Ti%C3%A9')->assertOk()->assertJsonCount(0, 'features')->assertJsonCount(30, 'horsCarte');
});

it('dit qu’une page de résultats n’existe plus et mène à la dernière, critères gardés', function () {
    $adresse = '/ecoles/?'.http_build_query($this->recherche + ['page' => 3]);
    expect(placeNumeros(placePage($adresse)))->toHaveCount(6);
    // Six fiches sont retirées entre deux visites.
    Campus::query()->whereBetween('public_number', [910001, 910006])->each(fn (Campus $site) => $site->update(['publication' => 'retiree', 'retired_at' => now()]));
    $page = placePage($adresse, 404);
    expect($page->querySelector('h1')->textContent)->toContain('n’existe plus');
    $derniere = placeLien($page, 'main .bouton');
    expect(placeParametres($derniere))->toEqual($this->recherche + ['page' => '2'])->and(placeNumeros(placePage($derniere)))->toHaveCount(12);
});

it('nomme la zone et la distance parmi les critères, et les retire sans perdre les autres', function (string $vue) {
    $adresse = '/ecoles/?'.http_build_query($this->recherche + ['vue' => $vue, 'cadre' => '11,-5,12,-4', 'rayon' => '3000', 'domaine' => 'disparu']);
    $page = placePage($adresse);
    $retirer = [];
    foreach ($page->querySelectorAll('.criteres-actifs a') as $lien) {
        $retirer[] = array_values(array_diff(['niveau', 'domaine', 'cadre', 'rayon'], array_keys(placeParametres($lien->getAttribute('href')))));
    }
    expect($retirer)->toBe([['niveau'], ['domaine'], ['rayon'], ['cadre'], ['niveau', 'domaine', 'cadre', 'rayon']])
        ->and($page->querySelector('.criteres-actifs')->textContent)->toContain('disparu', 'Zone de la carte', '3 km')
        ->and($page->querySelector('main')->textContent)->toContain('seules les fiches avec un point');
    // Le dernier lien efface les filtres et garde les mots, le tri et la vue.
    expect(placeParametres($page->querySelector('.criteres-actifs a:last-of-type')->getAttribute('href')))
        ->toMatchArray(['q' => 'Primaire', 'ou' => 'Tié-Tié', 'tri' => 'nom']);
})->with(['liste', 'carte']);

it('tient prête la pastille du rayon là où le lecteur peut le changer sur place', function () {
    foreach (['vue=carte', 'tri=proches'] as $vue) {
        $page = placePage('/ecoles/?'.$vue);
        expect($page->querySelector('.criteres-actifs')->hasAttribute('hidden'))->toBeTrue()
            ->and($page->querySelector('[data-pastille-rayon]')->hasAttribute('hidden'))->toBeTrue()
            ->and($page->querySelector('[data-attente-gps]')->hasAttribute('hidden'))->toBe($vue === 'vue=carte');
        $choisi = placePage('/ecoles/?rayon=1000&'.$vue);
        expect($choisi->querySelector('.criteres-actifs')->hasAttribute('hidden'))->toBeFalse()
            ->and($choisi->querySelector('[data-pastille-rayon]')->hasAttribute('hidden'))->toBeFalse()
            ->and($choisi->querySelector('[data-pastille-rayon]')->textContent)->toContain('À moins de 1 km')
            ->and($choisi->querySelector('[data-attente-gps]')->textContent)->toContain('Tous les résultats sont affichés');
    }
    // La liste ordinaire ne calcule aucune distance : elle n’a rien à préparer.
    expect(placePage('/ecoles/')->querySelector('.criteres-actifs, [data-attente-gps]'))->toBeNull();
});

it('dessine le genre d’établissement sur chaque ligne, sur la carte comme dans la liste', function (array $cycles, string $recherche, string $embleme) {
    $site = Campus::factory()->publiee()->create(['public_number' => 910300, 'public_slug' => 'genre', 'city' => 'Oyo', 'district' => null, 'neighbourhood' => null, 'latitude' => -1.15, 'longitude' => 15.97, 'position_source' => 'relais']);
    foreach ($cycles as $cycle) {
        $site->cycles()->create(['cycle' => $cycle]);
    }
    $dessin = placePage('/ecoles/?ville=Oyo'.$recherche)->querySelector('[data-resultat="910300"] .embleme');
    expect($dessin->getAttribute('data-embleme'))->toBe($embleme)
        // Le dessin ne dit rien de plus que les niveaux écrits à côté.
        ->and($dessin->getAttribute('aria-hidden'))->toBe('true');
    $this->getJson('/carte/ecoles.geojson?ville=Oyo'.$recherche)->assertOk()->assertJsonPath('features.0.properties.embleme', $embleme);
    expect(placePage('/ecoles/?vue=carte')->querySelector('template[data-embleme="'.$embleme.'"]'))->not->toBeNull();
})->with([
    'une école' => [['maternelle', 'primaire'], '', 'ecole'],
    'un établissement supérieur' => [['superieur'], '', 'superieur'],
    'une formation à un métier' => [['technique'], '', 'metier'],
    'des cours de langues' => [['autre_formation'], '', 'metier'],
    'un groupe scolaire avec un lycée technique' => [['college', 'lycee', 'technique'], '', 'ecole'],
    'le même, cherché pour le technique' => [['college', 'lycee', 'technique'], '&niveau=T', 'metier'],
    'le même, cherché pour une classe' => [['primaire', 'superieur'], '&niveau=P', 'ecole'],
    'des niveaux inconnus' => [[], '', 'neutre'],
]);

it('propose, sans rien élargir seule, de garder le lieu ou la matière, avec le nombre que chaque lien ouvre', function () {
    $page = placePage('/ecoles/?q=Anglais&ou=Ti%C3%A9-Ti%C3%A9');
    expect(placeNumeros($page))->toBe([])->and($page->querySelector('.aucun h2')->textContent)->toContain('Anglais', 'Tié-Tié')
        ->and($page->querySelector('input[name=q]')->getAttribute('value'))->toBe('Anglais')
        ->and($page->querySelector('input[name=ou]')->getAttribute('value'))->toBe('Tié-Tié');
    $pistes = [];
    foreach ($page->querySelectorAll('.aucun .pistes-secours a') as $lien) {
        preg_match('/^(.*?)\s*(\d+) résultats?$/u', trim((string) preg_replace('/\s+/u', ' ', $lien->textContent)), $lu);
        $pistes[$lu[1]] = (int) $lu[2];
        expect(placePage($lien->getAttribute('href'))->querySelector('#resultats')->textContent)->toStartWith($lu[2].' ');
    }
    expect($pistes)->toBe(['Voir les écoles · Tié-Tié' => 30, 'Chercher « Anglais » à Brazzaville' => 1])
        ->and($page->querySelector('.aucun')->textContent)->not->toContain('910200');
});

it('distingue une panne d’une recherche sans résultat et garde la saisie', function () {
    DB::statement('alter table campuses rename to campuses_absente');
    $page = placePage('/ecoles/?q=Anglais&ou=Ti%C3%A9-Ti%C3%A9', 503);
    expect($page->querySelector('main')->textContent)->toContain('Réessayer')->not->toContain('Aucun résultat')->not->toContain('Aucune page')
        ->and($page->querySelector('input[name=q]')->getAttribute('value'))->toBe('Anglais');
});
