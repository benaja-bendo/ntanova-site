<?php

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\Institution;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Admin/demandes.php';

/** Le repère d'une ligne : le logo public de l'établissement, sinon le dessin de sa famille. Jamais les deux. */
function ecoleAvecRepere(int $numero, array $genres = []): Campus
{
    $site = Campus::factory()->for(Institution::factory()->create(['name' => 'École fictive '.$numero]))->publiee()->create([
        'public_number' => $numero, 'public_slug' => 'fictive', 'city' => 'Oyo', 'district' => null, 'neighbourhood' => null,
        'latitude' => -1.15, 'longitude' => 15.97, 'position_source' => 'relais',
    ]);
    $site->cycles()->create(['cycle' => 'primaire']);
    foreach ($genres as $genre) {
        CampusMedia::factory()->create(['kind' => $genre] + ($genre === 'logo' ? ['campus_id' => null, 'institution_id' => $site->institution_id] : ['campus_id' => $site->id]));
    }

    return $site;
}

function ligneDeLEcole(int $numero, string $recherche = 'ville=Oyo'): Element
{
    return HTMLDocument::createFromString(test()->get('/ecoles/?'.$recherche)->assertOk()->getContent(), LIBXML_NOERROR)
        ->querySelector('[data-resultat="'.$numero.'"]');
}

it('montre le logo entier, et laisse façade et enseigne sur la fiche', function () {
    $site = ecoleAvecRepere(910400, ['logo', 'cover', 'signboard', 'gallery']);
    ecoleAvecRepere(910401, ['cover']);
    $logo = CampusMedia::query()->where('kind', 'logo')->sole();
    // L'aperçu garde la forme du logo ; la vignette le couperait au carré.
    $adresse = route('annuaire.media', [910400, $logo->public_code, 'apercu'], false);

    $ligne = ligneDeLEcole(910400);
    expect($ligne->querySelectorAll('img')->length)->toBe(1)->and($ligne->querySelector('.embleme'))->toBeNull()
        ->and($ligne->querySelector('.logo-ligne img')->getAttribute('src'))->toBe($adresse)
        ->and($ligne->querySelector('.logo-ligne img')->getAttribute('loading'))->toBe('lazy');
    $autre = ligneDeLEcole(910401);
    expect($autre->querySelector('img'))->toBeNull()->and($autre->querySelector('.embleme')->getAttribute('data-embleme'))->toBe('ecole');

    $points = collect($this->getJson('/carte/ecoles.geojson?ville=Oyo')->assertOk()->json('features'))->pluck('properties.logo', 'id');
    expect($points->all())->toEqual([910400 => $adresse, 910401 => null]);
    $this->get('/ecoles/oyo/')->assertOk()->assertSee($adresse, false)->assertDontSee('/vignette', false);
    $this->get($site->adressePublique())->assertOk()->assertSee('photo-couverture', false);
});

it('ne montre plus un logo retiré ou masqué en urgence, ni dans la liste ni sur la carte', function (string $retrait) {
    $site = ecoleAvecRepere(910400, ['logo']);
    $logo = CampusMedia::query()->sole();
    $this->get('/ecoles/?ville=Oyo')->assertSee($logo->public_code);
    if ($retrait === 'retire') {
        $logo->forceFill(['retired_at' => now()])->save();
    } else {
        ecriteParNtanova('rubriques', 'envoyee', ['site' => $site, 'section' => 'photos', 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé', 'target_key' => $logo->id]);
    }
    foreach (['/ecoles/?ville=Oyo', '/ecoles/?ville=Oyo&vue=carte', '/carte/ecoles.geojson?ville=Oyo', '/ecoles/oyo/', $site->adressePublique()] as $page) {
        $this->get($page)->assertOk()->assertDontSee($logo->public_code);
    }
    expect(ligneDeLEcole(910400)->querySelector('.embleme'))->not->toBeNull();
    $this->get(route('annuaire.media', [910400, $logo->public_code, 'apercu']))->assertNotFound();
})->with(['retire', 'urgent']);

it('ne lit pas la base une fois de plus quand les écoles et leurs logos se multiplient', function () {
    $lectures = function (string $page): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get($page)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ecoleAvecRepere(910400, ['logo']);
    $pages = ['/ecoles/?ville=Oyo', '/carte/ecoles.geojson?ville=Oyo'];
    $avant = array_map($lectures, $pages);
    foreach (range(910401, 910408) as $numero) {
        ecoleAvecRepere($numero, ['logo']);
    }
    expect(array_map($lectures, $pages))->toBe($avant);
});

it('dessine la famille du cours trouvé dans un établissement mixte', function () {
    $site = ecoleAvecRepere(910400);
    $site->cycles()->create(['cycle' => 'superieur']);
    CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'title' => 'Licence Géologie']);
    $dessin = fn (string $recherche): string => ligneDeLEcole(910400, $recherche)->querySelector('.embleme')->getAttribute('data-embleme');
    expect([$dessin('ville=Oyo&niveau=P'), $dessin('q=geologie'), $dessin('ville=Oyo')])->toBe(['ecole', 'superieur', 'superieur']);
});
