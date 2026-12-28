<?php

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\GeoDivision;
use App\Models\Institution;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Une école fictive de l'annuaire, avec ses niveaux et ses formations. */
function fautesEcole(int $numero, string $nom, string $ville, ?string $arrondissement, array $cycles, array $formations = [], array $champs = []): Campus
{
    $site = Campus::factory()->publiee()->create([
        'institution_id' => Institution::factory()->create(['name' => $nom])->id,
        'public_number' => $numero, 'public_slug' => 'ecole', 'city' => $ville, 'district' => $arrondissement, ...$champs,
    ]);
    foreach ($cycles as $cycle) {
        $site->cycles()->create(['cycle' => $cycle]);
    }
    foreach ($formations as $formation) {
        $site->programs()->create(['cycle' => $cycles[0], 'schedules' => ['soir'], ...$formation]);
    }

    return $site;
}

/** Les numéros des écoles présentées comme résultats, triés. */
function fautesNumeros(HTMLDocument $page): array
{
    $numeros = [];
    foreach ($page->querySelectorAll('[data-liste] [data-resultat]') as $resultat) {
        $numeros[] = (int) $resultat->getAttribute('data-resultat');
    }
    sort($numeros);

    return $numeros;
}

function fautesPage(array $adresse): HTMLDocument
{
    $reponse = test()->get('/ecoles/?'.http_build_query($adresse))->assertOk();

    return HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR);
}

function fautesTexte(HTMLDocument $page, string $selecteur): ?string
{
    $texte = $page->querySelector($selecteur)?->textContent;

    return $texte === null ? null : trim((string) preg_replace('/\s+/u', ' ', $texte));
}

/** Les liens d'un bloc : leur texte et leur adresse. */
function fautesLiens(HTMLDocument $page, string $selecteur): array
{
    $liens = [];
    foreach ($page->querySelectorAll($selecteur.' a') as $lien) {
        $liens[trim((string) preg_replace('/\s+/u', ' ', $lien->textContent))] = $lien->getAttribute('href');
    }

    return $liens;
}

beforeEach(function () {
    $anglais = ['title' => 'Anglais pour adultes', 'domain_name' => 'Langues'];
    fautesEcole(760001, 'Centre Les Palmiers', 'Brazzaville', 'Moungali', ['autre_formation'], [$anglais, ['title' => 'Informatique bureautique']],
        ['neighbourhood' => 'Moukondo']);
    fautesEcole(760002, 'École des Tourterelles', 'Pointe-Noire', 'Tié-Tié', ['maternelle', 'primaire']);
    fautesEcole(760003, 'Groupe scolaire La Traversée', 'Pointe-Noire', 'Loandjili', ['maternelle', 'primaire', 'college'], [], ['landmark' => 'Portail bleu, entrée par la cour']);
    fautesEcole(760004, 'Lycée des Confluences', 'Brazzaville', 'Ouenzé', ['lycee'], [['title' => 'Série C', 'track' => 'c', 'diploma' => 'bac']]);
    fautesEcole(760005, 'Institut Mbongui', 'Brazzaville', 'Poto-Poto', ['superieur'], [['title' => 'Comptabilité et gestion', 'diploma' => 'licence']]);
    fautesEcole(760006, 'Atelier des métiers du bois', 'Ouesso', null, ['technique'], [['title' => 'Menuiserie', 'diploma' => 'cap', 'schedules' => ['jour']]]);
    fautesEcole(760007, 'Académie Zanzibar', 'Impfondo', null, ['primaire'], [], ['publication' => Publication::Brouillon]);
    fautesEcole(760008, 'Institut Kilimandjaro', 'Mossendjo', null, ['primaire'], [], ['publication' => Publication::Retiree, 'retired_at' => now()]);
});

/*
 * La table de cas : ce que la personne écrit, les écoles attendues, la phrase « Résultats pour … » (null : rien n'est corrigé)
 * et les corrections proposées sans choisir à sa place.
 */
it('trouve la bonne école, et le dit quand un mot est corrigé', function (array $adresse, array $ecoles, ?string $corrige = null, array $proposes = []) {
    $page = fautesPage($adresse);

    expect(fautesNumeros($page))->toBe($ecoles)
        ->and(fautesTexte($page, '[data-correction] span'))->toBe($corrige === null ? null : 'Résultats pour '.$corrige)
        ->and(array_keys(fautesLiens($page, '[data-vouliez-vous]')))->toBe($proposes)
        ->and((int) fautesTexte($page, '#resultats'))->toBe(count($ecoles))
        ->and($page->querySelector('input[name="q"]')->getAttribute('value') ?? '')->toBe(Str::squish($adresse['q'] ?? ''));

    $carte = $this->get('/carte/ecoles.geojson?'.http_build_query($adresse))->assertOk();
    $surLaCarte = array_column([...array_column($carte->json('features'), 'properties'), ...$carte->json('horsCarte')], 'id');
    sort($surLaCarte);
    expect(array_map(intval(...), $surLaCarte))->toBe($ecoles)->and($carte->json('total'))->toBe(count($ecoles));
})->with([
    // Les recherches justes : même réponse qu'avant, sans phrase de correction.
    'ville' => [['q' => 'Brazzaville'], [760001, 760004, 760005]],
    'ville en majuscules' => [['q' => 'BRAZZAVILLE'], [760001, 760004, 760005]],
    'début d’un mot' => [['q' => 'brazza'], [760001, 760004, 760005]],
    'ville composée' => [['q' => 'pointe noire'], [760002, 760003]],
    'niveau' => [['q' => 'maternelle'], [760002, 760003]],
    'niveau au pluriel' => [['q' => 'écoles maternelles'], [760002, 760003]],
    'mot abrégé' => [['q' => 'info'], [760001]],
    'diplôme court' => [['q' => 'bac'], [760004]],
    'formation et ville' => [['q' => 'menuiserie Ouesso'], [760006]],
    'numéro d’école' => [['q' => '760003'], [760003]],
    'série' => [['q' => 'série C'], [760004]],
    'mot du repère' => [['q' => 'portail bleu'], [760003]],
    'phrase entière' => [['q' => 'je cherche une maternelle à Pointe-Noire'], [760002, 760003]],
    'nom doublé, sans les « métiers »' => [['q' => 'Tié-Tié'], [760002]],
    'lieu dans son champ' => [['ou' => 'Moungali'], [760001]],

    // Une seule correction évidente : appliquée et dite.
    'lettre double oubliée' => [['q' => 'Brazaville'], [760001, 760004, 760005], 'Brazzaville'],
    'tout en majuscules' => [['q' => 'BRAZAVILLE'], [760001, 760004, 760005], 'Brazzaville'],
    'deux espaces' => [['q' => '  Brazaville   anglais '], [760001], 'Brazzaville anglais'],
    'émoji' => [['q' => 'Brazaville 😀'], [760001, 760004, 760005], 'Brazzaville'],
    'z écrit s' => [['q' => 'brasaville'], [760001, 760004, 760005], 'Brazzaville'],
    'lettres inversées' => [['q' => 'brazzavlile'], [760001, 760004, 760005], 'Brazzaville'],
    'ville composée collée' => [['q' => 'pointenoire'], [760002, 760003], 'Pointe-Noire'],
    'ville composée collée et fautive' => [['q' => 'pointnoire'], [760002, 760003], 'Pointe-Noire'],
    'lettre oubliée dans un arrondissement' => [['q' => 'mougali'], [760001], 'Moungali'],
    'arrondissement composé collé' => [['q' => 'tietie'], [760002], 'Tié-Tié'],
    'autre arrondissement composé' => [['q' => 'potopoto'], [760005], 'Poto-Poto'],
    'arrondissement écrit comme il se dit' => [['q' => 'wenzé'], [760004], 'Ouenzé'],
    'quartier' => [['q' => 'mukondo'], [760001], 'Moukondo'],
    'lettre oubliée dans un autre arrondissement' => [['q' => 'loanjili'], [760003], 'Loandjili'],
    'maternel' => [['q' => 'maternel'], [760002, 760003], 'maternelle'],
    'école maternel' => [['q' => 'école maternel'], [760002, 760003], 'école maternelle'],
    'ECOLE MATERNEL' => [['q' => 'ECOLE  MATERNEL'], [760002, 760003], 'ecole maternelle'],
    'primaire' => [['q' => 'primaiire'], [760002, 760003], 'primaire'],
    'collège' => [['q' => 'colege'], [760003], 'collège'],
    'lycée' => [['q' => 'licée'], [760004], 'lycée'],
    'supérieur' => [['q' => 'superieure'], [760005], 'supérieur'],
    'menuiserie' => [['q' => 'menuisrie'], [760006], 'menuiserie'],
    'formation au pluriel' => [['q' => 'menuiseries'], [760006], 'menuiserie'],
    'informatique' => [['q' => 'informatik'], [760001], 'informatique'],
    'comptabilité' => [['q' => 'comtabilité'], [760005], 'comptabilité'],
    'anglais' => [['q' => 'anglias'], [760001], 'anglais'],
    'diplôme' => [['q' => 'licance'], [760005], 'licence'],
    'pluriel mal écrit' => [['q' => 'palmiés'], [760001], 'Palmiers'],
    'cour pour cours' => [['q' => 'cour d’anglais'], [760001], 'cours d’anglais'],
    'baccalauréat' => [['q' => 'baccalauréat'], [760004], 'bac'],
    'baccalauréat mal écrit' => [['q' => 'bacalauréat'], [760004], 'bac'],
    'université' => [['q' => 'université'], [760005], 'supérieur'],
    'nom d’école' => [['q' => 'tourterele'], [760002], 'Tourterelles'],
    'nom d’école, autre faute' => [['q' => 'école traverssée'], [760003], 'école Traversée'],
    'deux mots mal écrits' => [['q' => 'menuisrie ouésso'], [760006], 'menuiserie ouésso'],
    'deux fautes à la fois' => [['q' => 'anglias brazaville'], [760001], 'anglais Brazzaville'],
    'lieu mal écrit dans son champ' => [['ou' => 'mougali'], [760001], 'Moungali'],
    'mot et lieu' => [['q' => 'maternel', 'ou' => 'tietie'], [760002], 'maternelle · Tié-Tié'],

    'même son, autre début' => [['q' => 'englais'], [760001], 'anglais'],
    'même son, au milieu' => [['q' => 'primère'], [760002, 760003], 'primaire'],
    'lettre muette' => [['q' => 'contabilité'], [760005], 'comptabilité'],
    'ville abrégée' => [['q' => 'braza'], [760001, 760004, 760005], 'Brazzaville'],
    'ville en deux lettres' => [['q' => 'maternelle PN'], [760002, 760003], 'maternelle Pointe-Noire'],
    'ville abrégée dans son champ' => [['ou' => 'bzv'], [760001, 760004, 760005], 'Brazzaville'],
    'classe de collège' => [['q' => '6ème'], [760003], 'collège'],
    'classe de lycée' => [['q' => 'terminale'], [760004], 'lycée'],
    'crèche, quand il n’y en a pas' => [['q' => 'crèche'], [760002, 760003], 'maternelle'],
    'métier' => [['q' => 'comptable'], [760005], 'comptabilité'],

    // Plusieurs corrections possibles, ou une moins sûre : proposées, jamais choisies.
    'secondaire' => [['q' => 'secondaire'], [], null, ['collège', 'lycée']],
    'deux fautes dans un mot' => [['q' => 'menusrie'], [], null, ['menuiserie']],
    'deux fautes, autre formation' => [['q' => 'infomatke'], [], null, ['informatique']],
    'mot de quatre lettres' => [['q' => 'boiz'], [], null, ['bois']],

    // Rien à corriger : ni faux résultat, ni proposition.
    'mot inconnu' => [['q' => 'xyzabc'], []],
    'mot court' => [['q' => 'boi'], [760006]],
    'mot court inconnu' => [['q' => 'bax'], []],
    'numéro inconnu' => [['q' => '760009'], []],
    'classe' => [['q' => 'CM2'], []],
    'mot court au milieu d’un autre' => [['q' => 'eau'], []],
    'série inconnue' => [['q' => 'série D'], []],
    'ville d’un brouillon' => [['q' => 'Impfonddo'], []],
    'école retirée' => [['q' => 'Kilimanjaro'], []],
    'émoji seul' => [['q' => '😀'], []],
    'lieu inconnu' => [['ou' => 'xyzabc'], []],
]);

it('cherche exactement les mots tapés quand la personne le demande', function () {
    $page = fautesPage(['q' => 'Brazaville', 'vue' => 'carte']);
    $exact = fautesLiens($page, '[data-correction]')['Chercher exactement « Brazaville »'];
    expect($exact)->toContain('q=Brazaville', 'vue=carte', 'exact=1')
        ->and($page->querySelector('[data-exploration]')->getAttribute('data-source'))->toContain('q=Brazaville');

    $page = HTMLDocument::createFromString($this->get($exact)->assertOk()->getContent(), LIBXML_NOERROR);
    expect(fautesNumeros($page))->toBe([])->and($page->querySelector('[data-correction]'))->toBeNull()
        ->and(array_keys(fautesLiens($page, '[data-vouliez-vous]')))->toBe(['Brazzaville'])
        ->and(fautesLiens($page, '[data-vouliez-vous]')['Brazzaville'])->toContain('q=Brazzaville')->not->toContain('exact');
    $this->get('/carte/ecoles.geojson?q=Brazaville&exact=1')->assertOk()->assertJsonPath('total', 0);
});

it('donne sur une page vide des pistes qui mènent à des écoles', function (array $adresse, array $libelles) {
    $page = fautesPage($adresse);
    $liens = fautesLiens($page, '.aucun');
    // Le nombre écrit est celui que le lien ouvre ; « Modifier la recherche » remonte aux champs de la même page.
    expect(fautesNumeros($page))->toBe([])->and($liens['Modifier la recherche'] ?? null)->toBe('#q');
    unset($liens['Modifier la recherche']);
    expect(array_keys($liens))->toBe([...$libelles, 'Voir tout l’annuaire']);
    foreach ($liens as $libelle => $lien) {
        $reponse = $this->get($lien)->assertOk()->assertSee('data-resultat', false);
        if (preg_match('/(\d+) (?:résultats?|pages?)$/u', $libelle, $annonce)) {
            expect((int) fautesTexte(HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR), '#resultats'))->toBe((int) $annonce[1]);
        }
    }
})->with([
    'mot inconnu : les villes' => [['q' => 'xyzabc'], ['Brazzaville 3 fiches', 'Pointe-Noire 2 fiches', 'Ouesso 1 fiche']],
    'mot inconnu avec un lieu : la même ville' => [['q' => 'xyzabc', 'ou' => 'Brazaville'], ['Voir les écoles · Brazzaville 3 résultats']],
    'formation absente de cette ville' => [['q' => 'menuisrie', 'ou' => 'Moungali'], ['Voir les écoles · Moungali 1 résultat', 'Chercher « menuiserie » à Ouesso 1 résultat']],
    'filtre qui cache la bonne réponse' => [['q' => 'menuisrie', 'niveau' => 'S'], ['Chercher « menuiserie » sans les filtres 1 résultat']],
    'classe sans école qui la publie' => [['q' => 'CM2'], ['Chercher « primaire » 2 résultats']],
    'niveau absent de ce lieu' => [['ou' => 'Moungali', 'niveau' => 'L'], ['Même recherche à Brazzaville 1 résultat']],
    'un mot sur deux' => [['q' => 'xyzabc Brazaville'], ['Chercher « Brazzaville » 3 résultats']],
    'deux mots justes sans école commune' => [['q' => 'menuiserie moungali'], ['Chercher sans « moungali » 1 résultat', 'Chercher sans « menuiserie » 1 résultat']],
]);

it('montre d’abord l’école qui porte les mots cherchés', function () {
    fautesEcole(760030, 'Centre des Manguiers', 'Brazzaville', null, ['primaire'], [], ['updated_at' => now()->subYear()]);
    fautesEcole(760031, 'École du Fleuve', 'Brazzaville', null, ['primaire'], [], ['landmark' => 'Rue des Manguiers']);
    $ordre = fn (array $adresse): array => array_map(fn ($resultat) => $resultat->getAttribute('data-resultat'),
        iterator_to_array(fautesPage($adresse)->querySelectorAll('[data-liste] [data-resultat]')));

    expect($ordre(['q' => 'manguiers']))->toBe(['760030', '760031'])
        ->and($ordre(['q' => 'manguiers', 'tri' => 'recentes']))->toBe(['760031', '760030']);
});

it('garde les mots tapés d’une page à l’autre', function () {
    foreach (range(1, 13) as $rang) {
        fautesEcole(761000 + $rang, 'École nº '.$rang, 'Dolisie', null, ['primaire']);
    }
    $suite = fautesPage(['q' => 'Dolizie'])->querySelector('a[rel="next"]')->getAttribute('href');
    expect($suite)->toContain('q=Dolizie', 'page=2');
    $page = HTMLDocument::createFromString($this->get($suite)->assertOk()->getContent(), LIBXML_NOERROR);
    expect(fautesNumeros($page))->toHaveCount(1)->and(fautesTexte($page, '[data-correction] span'))->toBe('Résultats pour Dolisie');
});

it('oublie aussitôt ce qui quitte l’annuaire et apprend ce qui y entre', function () {
    $corrige = fn (string $q): ?string => fautesTexte(fautesPage(['q' => $q]), '[data-correction] span');
    expect($corrige('menuisrie'))->toBe('Résultats pour menuiserie')->and($corrige('Zanzibbar'))->toBeNull();

    // Sans passer par les modèles : une reprise écrit directement dans la base.
    DB::table('campus_programs')->where('title', 'Menuiserie')->update(['retired_at' => now()]);
    DB::table('campuses')->where('public_number', 760007)->update(['publication' => 'publiee']);
    expect($corrige('menuisrie'))->toBeNull()->and($corrige('Zanzibbar'))->toBe('Résultats pour Zanzibar');

    DB::table('campuses')->where('public_number', 760007)->update(['publication' => 'retiree', 'retired_at' => now()]);
    expect($corrige('Zanzibbar'))->toBeNull();
    $this->get('/ecoles/?q=Zanzibbar')->assertDontSee('Zanzibar');
});

it('ne remplace pas un lieu du pays bien écrit par un lieu qui lui ressemble', function () {
    fautesEcole(760020, 'École du Pont', 'Kinkala', null, ['primaire']);
    expect(fautesTexte(fautesPage(['q' => 'Kinkalla']), '[data-correction] span'))->toBe('Résultats pour Kinkala')
        ->and(fautesTexte(fautesPage(['q' => 'Kinbala']), '[data-correction] span'))->toBe('Résultats pour Kinkala');
    GeoDivision::forceCreate(['level' => 2, 'name' => 'Kinbala', 'slug' => 'kinbala', 'path' => '/kinbala', 'kind' => 'localite', 'country_code' => 'CG']);
    expect(fautesTexte(fautesPage(['q' => 'Kinbala']), '[data-correction] span'))->toBeNull();
});

it('échappe les mots tapés et borne ce qui est lu', function () {
    $this->get('/ecoles/?'.http_build_query(['q' => '<script>alert(1)</script> Brazaville']))->assertOk()->assertDontSee('<script>alert(1)', false);
    $this->get('/ecoles/?'.http_build_query(['q' => '"><b>Brazaville</b>']))->assertOk()->assertDontSee('<b>', false);
    $this->get('/ecoles/?'.http_build_query(['q' => str_repeat('brazavile ', 9), 'ou' => str_repeat('mougali ', 14)]))->assertOk();
    $this->get('/ecoles/?q='.str_repeat('a', 101))->assertStatus(400);
    $this->get('/ecoles/?q=Brazaville&exact=oui')->assertStatus(400);
});

it('ne fait pas plus de requêtes quand l’annuaire grandit', function () {
    $requetes = function (string $adresse): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($adresse)->assertOk();

        return count(DB::getQueryLog());
    };
    $adresses = ['/ecoles/?q=Brazaville', '/ecoles/?q=secondaire', '/ecoles/?q=xyzabc+Brazaville&ou=mougali', '/carte/ecoles.geojson?q=Brazaville'];
    $avant = array_map($requetes, $adresses);
    foreach (range(1, 40) as $rang) {
        $site = fautesEcole(762000 + $rang, 'Complexe Horizon '.$rang, 'Brazzaville', 'Moungali', ['college', 'lycee']);
        CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'college', 'title' => 'Atelier '.$rang]);
    }
    expect(array_map($requetes, $adresses))->each->toBeLessThanOrEqual(max($avant))
        // Une lecture de plus, quel que soit le nombre d'écoles : le niveau de chaque page.
        // Et une écriture : le compteur des recherches.
        ->and(max($avant))->toBeLessThanOrEqual(16);
});
