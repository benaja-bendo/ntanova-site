<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\SchoolMembership;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as Adresse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;

/*
 * L'administration tutoie la personne qui l'utilise. L'école, elle, est toujours vouvoyée :
 * une phrase commune aux deux s'écrit sans « tu » ni « vous ».
 */

/** @return list<string> Les mots qui vouvoient, avec un peu de texte autour. */
function vouvoiements(string $texte): array
{
    // Des noms et des mots invariables finissent aussi par « ez », comme les noms de famille tirés au hasard.
    preg_match_all('/.{0,45}(?<![\p{L}’-])(?:vous|votre|vos|dites|faites|(?!assez|chez|rez|nez|lisez-moi|(?:cort|fernand|gimen|gom|gonzal|hernand|lop|martin|per|rodrigu|sanch)ez\b)\p{L}{2,}ez)(?!\p{L}).{0,45}/iu', $texte, $trouves);

    return $trouves[0];
}

/** Ce que la personne lit : sans les réglages du navigateur, ni ce que l'école écrit ou lira. */
function texteLu(string $html): string
{
    $html = preg_replace(['#<(script|style|head)\b.*?</\1>#s', '#<([a-z]+)[^>]*\bdata-texte-envoye\b[^>]*>.*?</\1>#s'], ' ', $html);
    preg_match_all('/\b(?:placeholder|aria-label|title|alt)="([^"]*)"/', $html, $attributs);

    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)).' '.implode(' . ', $attributs[1]), ENT_QUOTES));
}

test('le détecteur voit un vouvoiement, et laisse passer le reste', function () {
    expect(vouvoiements('Vérifiez la page. Rien sans votre accord.'))->toHaveCount(1)->and(vouvoiements('Choisissez.'))->toHaveCount(1)
        ->and(vouvoiements('Tu publies chez toi, c’est assez. Rendez-vous.'))->toHaveCount(1)
        ->and(vouvoiements('Laura Rodriguez · Titulaire. Ana Lopez.'))->toBe([])->and(vouvoiements('Opérez et espérez.'))->toHaveCount(1)
        ->and(vouvoiements('Tu relis, puis tu publies chez NTanova.'))->toBe([]);
});

test('chaque page de l’administration tutoie, vide ou remplie', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    $pages = array_filter(pagesPrivees(), fn (array $page): bool => $page['interne']);
    $agent = reset($pages)['personne'];
    $direction = SchoolMembership::factory()->directeurDuSite(Campus::query()->where('public_number', 710004)->sole())->create();
    app(ProposerRubrique::class)->enregistrer($direction->user, $direction->campus_id, 'mot_direction', $direction->id, ['statement_body' => 'Bienvenue.', 'statement_stated_on' => ContenuRubrique::jour()]);
    $ecarts = [];
    // L'aperçu montre la page des familles, avec leurs mots.
    $pages = array_filter($pages, fn (array $page): bool => $page['nom'] !== 'admin.rubriques.apercu-famille');
    foreach ($pages as ['nom' => $nom, 'adresse' => $adresse]) {
        $page = $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($adresse);
        foreach ($page->isOk() ? vouvoiements(texteLu($page->getContent())) : [] as $phrase) {
            $ecarts[] = "{$nom} : {$phrase}";
        }
    }
    expect(array_values(array_unique($ecarts)))->toBe([])->and(count($pages))->toBeGreaterThan(40);
});

test('un formulaire vide de l’administration répond en tutoyant', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    $pages = array_filter(pagesPrivees(), fn (array $page): bool => $page['interne']);
    $agent = reset($pages)['personne'];
    $site = Campus::query()->where('public_number', 710004)->sole();
    $connus = ['site' => $site->id, 'ecole' => $site->institution_id, 'rubrique' => 'mot_direction', 'operation' => 'creer'];
    $ecarts = [];
    $lus = 0;
    foreach (Route::getRoutes()->getRoutesByMethod()['POST'] as $route) {
        /** @var Adresse $route */
        if (! str_starts_with($route->uri(), 'admin') || array_diff($route->parameterNames(), array_keys($connus))) {
            continue;
        }
        $reponse = $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->from(route('admin'))->post(route($route->getName(), array_intersect_key($connus, array_flip($route->parameterNames()))));
        foreach (Arr::flatten(data_get(json_decode(json_encode(session('errors')), true) ?? [], '*.messages') ?? []) as $message) {
            $lus++;
            foreach (vouvoiements($message) as $phrase) {
                $ecarts[] = $route->getName().' : '.$phrase;
            }
        }
        $this->flushSession();
    }
    expect(array_values(array_unique($ecarts)))->toBe([])->and($lus)->toBeGreaterThan(20);
});

test('aucune phrase de l’administration n’est écrite au « vous », même dans un cas rare', function () {
    $ecarts = [];
    foreach (Finder::create()->files()->in([resource_path('views/admin'), app_path('Http/Controllers/Admin'), app_path('Actions/Pilotage')])->name('*.php') as $fichier) {
        // Les commentaires et ce que lira l'école ne sont pas des phrases adressées à l'administration.
        $source = preg_replace(['#\{\{--.*?--\}\}#s', '#/\*.*?\*/#s', '#^\s*//.*$#m', '#<([a-z]+)[^>]*\bdata-texte-envoye\b[^>]*>.*?</\1>#s'], ' ', $fichier->getContents());
        foreach (vouvoiements($source) as $phrase) {
            $ecarts[] = $fichier->getFilename().' : '.trim($phrase);
        }
    }
    expect($ecarts)->toBe([]);
});
