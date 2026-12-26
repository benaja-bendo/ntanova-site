<?php

use App\Actions\Ecoles\RecevoirSignalement;
use App\Enums\Publication;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Africa/Brazzaville'));
    Role::Relais->preparer();
    $this->relais = User::factory()->create();
    $this->relais->assignRole('relais');
    $this->agent = agentInterne('decideur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

/** @param array<string,mixed> $champs */
function releveAExaminer(User $relais, string $nom, array $champs = [], bool $photo = true): SchoolReport
{
    test()->travel(1)->minutes();
    $item = app(RecevoirSignalement::class)->terrain($relais, $relais->id, $champs + [
        'id' => (string) Str::uuid(), 'type' => 'releve', 'prisLe' => '2026-12-22T10:20:00+01:00', 'nomEnseigne' => $nom, 'typeEcole' => 'privee',
        'niveaux' => ['primaire'], 'repere' => 'Portail vert', 'position' => ['latitude' => -4.8169, 'longitude' => 11.8954], 'precisionM' => 6,
        'numeroEnseigne' => null, 'direction' => 'vue', 'formationsVues' => [], 'vusSurPlace' => ['eau'], 'cloture' => 'oui',
    ]);
    foreach ($photo ? ['building', 'signboard'] : [] as $rang => $role) {
        $item->photos()->forceCreate(['role' => $role, 'path' => "releves/{$item->id}-{$rang}.webp", 'mime' => 'image/webp', 'size' => 10, 'width' => 1200, 'height' => 800,
            'taken_at' => '2026-12-22T10:20:00+01:00', 'subjects' => [], 'sha256' => hash('sha256', $item->id.$rang)]);
    }

    return $item;
}

function ecoleVoisine(string $nom, float $latitude): Campus
{
    $site = Campus::factory()->publiee()->for(Institution::factory()->create(['name' => $nom]))->create(['label' => null]);
    $site->forceFill(['city' => 'Pointe-Noire', 'district' => 'Loandjili', 'latitude' => $latitude, 'longitude' => 11.8954])->save();

    return $site;
}

function ecranReleve(SchoolReport $item, string $suite = ''): HTMLDocument
{
    return HTMLDocument::createFromString(test()->get(route('admin.signalements.examiner', $item).$suite)->assertOk()->getContent(), LIBXML_NOERROR);
}

function lu(?Element $partie): string
{
    return Str::squish($partie->textContent ?? '');
}

test('la photo, les faits, le lieu, ce qui cloche, puis trois décisions séparées', function () {
    ecoleVoisine('École des Tourterelles', -4.8259);
    $page = ecranReleve(releveAExaminer($this->relais, 'École Les Lauriers'));
    expect(array_map(lu(...), iterator_to_array($page->querySelectorAll('main h2'))))->toBe(['Ce que le relais a vu', 'Où c’est', 'Ce qui cloche', 'Ta décision'])
        ->and($page->querySelector('.examen-releve > :first-child img')->getAttribute('alt'))->toBe('Enseigne')
        ->and(array_map(lu(...), iterator_to_array($page->querySelectorAll('#decision > details > summary'))))->toBe(['Créer l’école', 'C’est une école déjà enregistrée', 'Demander une précision'])
        // Rien de choisi à la place de la personne. Refuser se tient à part.
        ->and($page->querySelectorAll('main details[open]')->length)->toBe(0)
        ->and($page->querySelector('#decision button[value=refuser]'))->toBeNull()->and($page->querySelector('.decisions-rares button[value=refuser]'))->not->toBeNull()
        ->and(lu($page->querySelector('.cloche-releve')))->toContain('Rien à signaler');
    // La carte est celle du site ; les mots disent la même chose sans elle.
    $carte = $page->querySelector('[data-carte-releve]');
    expect($page->saveHtml())->not->toContain('google')
        ->and($carte->hasAttribute('hidden'))->toBeTrue()->and(json_decode($carte->getAttribute('data-point'), true))->toBe(['latitude' => -4.8169, 'longitude' => 11.8954, 'precision' => 6])
        ->and(json_decode($carte->getAttribute('data-voisine'), true)['nom'])->toBe('École des Tourterelles')
        ->and(lu($page->querySelector('.lieu-releve')))->toContain('à 6 m près', '-4.8169, 11.8954', 'École des Tourterelles', 'à 1,0 km');
});

test('ce qui cloche se dit en phrases courtes, les mêmes dans la liste', function (array $champs, bool $photo, array $attendues) {
    ecoleVoisine('École des Tourterelles', -4.8259);
    $item = releveAExaminer($this->relais, 'École Les Lauriers', $champs, $photo);
    $page = ecranReleve($item);
    $liste = HTMLDocument::createFromString($this->get(route('admin.signalements.index'))->assertOk()->getContent(), LIBXML_NOERROR);
    foreach ($attendues as $phrase) {
        expect(lu($page->querySelector('.cloche-releve')))->toContain($phrase)->and(lu($liste->querySelector('.alertes-releve')))->toContain($phrase);
    }
})->with([
    'position imprécise' => [['precisionM' => 80], true, ['Position imprécise : à 80 m près']],
    'école trop proche' => [['position' => ['latitude' => -4.8262, 'longitude' => 11.8954]], true, ['Une école connue à 30 m : École des Tourterelles']],
    'champs vides' => [['niveaux' => [], 'repere' => null], true, ['Non relevé : niveaux, repère']],
    'sans photo ni position' => [['position' => null, 'precisionM' => null], false, ['Aucune position', 'Aucune photo']],
]);

test('un relevé sans photo ni position reste lisible, sans carte vide', function () {
    $page = ecranReleve(releveAExaminer($this->relais, 'École Les Lauriers', ['position' => null, 'precisionM' => null], false));
    expect($page->querySelector('[data-carte-releve]'))->toBeNull()->and($page->querySelector('.photos-examen img'))->toBeNull()
        ->and(lu($page->querySelector('.examen-releve')))->toContain('Aucune photo dans ce relevé', 'Le relais n’a pas pu prendre la position');
});

test('la question arrive mot pour mot au relais, puis le relevé suivant s’ouvre', function () {
    [$premier, $second, $troisieme] = array_map(fn (string $nom) => releveAExaminer($this->relais, $nom), ['École A', 'École B', 'École C']);
    $question = "Le portail est-il « vert » ou bleu ?\nReprends l’enseigne de face.";
    $this->post(route('admin.signalements.decider', $second), ['revision' => 1, 'geste' => 'preciser', 'message' => $question])
        ->assertRedirect(route('admin.signalements.examiner', $troisieme))->assertSessionHas('status', 'Question envoyée. C’était pour : École B.');
    // Ce que son application reçoit.
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    $this->withHeader('X-Relais-Auteur', $this->relais->id)->actingAs($this->relais);
    expect(collect($this->getJson('/api/v1/moi/releves')->assertOk()->json())->firstWhere('nomEnseigne', 'École B'))->toMatchArray(['statut' => 'a_corriger', 'messageAuRelais' => $question]);

    $this->flushHeaders();
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    // Le dernier ramène à celui qu'on avait passé ; ce qui attend le relais n'est plus à examiner.
    $this->post(route('admin.signalements.decider', $troisieme), ['revision' => 1, 'geste' => 'refuser', 'message' => 'Hors du Congo'])->assertRedirect(route('admin.signalements.examiner', $premier));
    $this->post(route('admin.signalements.decider', $premier), ['revision' => 1, 'geste' => 'refuser', 'message' => 'Doublon'])
        ->assertRedirect(route('admin.signalements.index'))->assertSessionHas('status', 'Refus enregistré. C’était pour : École A. Ce qui reste attend une réponse.');
    // Plus rien du tout : c'est seulement là que la file est vide.
    SchoolReport::query()->where('status', 'precision')->update(['status' => 'soumis']);
    $this->post(route('admin.signalements.decider', $second), ['revision' => 2, 'geste' => 'refuser', 'message' => 'Doublon'])
        ->assertRedirect(route('admin.signalements.index'))->assertSessionHas('status', 'Refus enregistré. C’était pour : École B. Il n’y a plus rien à examiner.');
});

test('un rattachement nomme l’école choisie, et le relais lit le message de NTanova', function () {
    $item = releveAExaminer($this->relais, 'École Les Lauriers');
    $site = ecoleVoisine('École des Tourterelles', -4.8259);
    $message = 'Merci. NTanova connaît déjà cette école : ces renseignements servent à relire sa fiche.';
    $champs = [];
    foreach (ecranReleve($item, '?site='.$site->id)->querySelectorAll('#fiche input[type=hidden]') as $champ) {
        $champs[$champ->getAttribute('name')] = $champ->getAttribute('value');
    }
    $this->post(route('admin.signalements.decider', $item), ['geste' => 'rattacher', 'compare' => '1', 'message' => $message] + $champs)
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Relevé rattaché à « École des Tourterelles ». Rien n’a été compté au relais. C’était pour : École Les Lauriers. Il n’y a plus rien à examiner.');
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    $this->withHeader('X-Relais-Auteur', $this->relais->id)->actingAs($this->relais);
    expect($this->getJson('/api/v1/moi/releves')->assertOk()->json('0'))->toMatchArray(['statut' => 'accepte', 'messageAuRelais' => $message]);
});

test('une école créée puis mise en ligne ne dit plus au relais « elle sera relue »', function (string $message, ?string $enLigne) {
    $item = releveAExaminer($this->relais, 'École Les Lauriers');
    $propose = lu(ecranReleve($item, '?creer=1')->querySelector('textarea[name=message]'));
    expect($propose)->toContain('Elle sera relue avant de paraître.');
    $message = str_replace('PROPOSE', $propose, $message);
    $site = Campus::factory()->brouillon()->create(['city' => 'Pointe-Noire']);
    $item->forceFill(['status' => 'rattache', 'campus_id' => $site->id, 'dialogue' => [['action' => 'creer', 'texte' => $message, 'le' => now()->toIso8601String()]]])->save();
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    $this->withHeader('X-Relais-Auteur', $this->relais->id)->actingAs($this->relais);
    expect($this->getJson('/api/v1/moi/releves')->assertOk()->json('0'))->toMatchArray(['messageAuRelais' => $message, 'pageEnLigne' => null]);

    $site->forceFill(['publication' => Publication::Publiee, 'public_number' => 797901, 'public_slug' => 'les-lauriers'])->save();
    expect($this->getJson('/api/v1/moi/releves')->assertOk()->json('0'))->toMatchArray(['messageAuRelais' => $enLigne, 'pageEnLigne' => 797901]);
})->with([
    'message proposé' => ['PROPOSE', null],
    'message complété à la main' => ['Belle photo ! PROPOSE', 'Belle photo !'],
    'message écrit à la main' => ['Merci, beau travail.', 'Merci, beau travail.'],
]);

test('on passe au suivant sans décider, et la fin de la liste se dit', function () {
    [$premier, $second] = array_map(fn (string $nom) => releveAExaminer($this->relais, $nom), ['École A', 'École B']);
    $page = ecranReleve($premier);
    expect(lu($page->querySelector('.suivant-releve')))->toContain('1 sur 2 à examiner')
        ->and($page->querySelector('.suivant-releve a')->getAttribute('href'))->toBe(route('admin.signalements.examiner', $second));
    expect(lu(ecranReleve($second)->querySelector('.suivant-releve')))->toContain('2 sur 2 à examiner', 'C’est le dernier de la liste.');
});

test('après une création, le brouillon reste à portée sur le relevé suivant', function () {
    [$premier, $second] = [releveAExaminer($this->relais, 'École A'), releveAExaminer($this->relais, 'Collège du Fleuve', ['position' => null, 'precisionM' => null])];
    $this->followingRedirects()->post(route('admin.signalements.decider', $premier), ['revision' => 1, 'geste' => 'creer', 'nom' => 'École A', 'type' => 'privee', 'ville' => 'Pointe-Noire', 'compare' => '1', 'message' => 'Merci.'])
        ->assertOk()->assertSeeText('Collège du Fleuve')->assertSeeText('École créée en brouillon : rien ne paraît encore. Rien n’a été compté au relais. C’était pour : École A.')
        ->assertSee(route('admin.catalogue.publier.voir', Campus::sole()));
});

test('refuser ou demander sans un mot se dit près du champ, et rien n’est décidé', function (string $geste, string $faute) {
    $item = releveAExaminer($this->relais, 'École A');
    $this->from(route('admin.signalements.examiner', $item))->followingRedirects()->post(route('admin.signalements.decider', $item), ['revision' => 1, 'geste' => $geste, 'message' => '  '])->assertSeeText($faute);
    expect($item->refresh()->status)->toBe('soumis');
})->with([['refuser', '« Motif du refus » est vide.'], ['preciser', '« Ta question » est vide.']]);

test('la liste montre une vignette, le lieu et la visite, sans une lecture de plus par relevé', function () {
    ecoleVoisine('École des Tourterelles', -4.8259);
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('admin.signalements.index'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $origine = releveAExaminer($this->relais, 'École A');
    releveAExaminer($this->relais, 'École A', ['type' => 'correction', 'corrigeReleveId' => $origine->request_id]);
    $compter();
    $avant = $compter();
    foreach (range(1, 10) as $i) {
        $autre = releveAExaminer($this->relais, 'École '.$i);
        $i % 2 ?: releveAExaminer($this->relais, 'École '.$i, ['type' => 'correction', 'corrigeReleveId' => $autre->request_id], false);
    }
    expect($compter())->toBe($avant);
    $page = HTMLDocument::createFromString($this->get(route('admin.signalements.index'))->getContent(), LIBXML_NOERROR);
    $ligne = $page->querySelector('.lignes-releves > a');
    expect($ligne->querySelector('img')->getAttribute('src'))->toBe(route('admin.signalements.photo', [$origine, $origine->photos->firstWhere('role', 'signboard')]))
        ->and(lu($ligne))->toContain('École A', 'Vers Pointe-Noire', 'visitée le 22 décembre 2026')
        ->and(lu($page->querySelector('.pages-liste')))->toContain('Page 1 sur 2');
});

test('les contacts privés ne se montrent qu’à qui les voit déjà, et la carte peut lire son fond', function () {
    $item = releveAExaminer($this->relais, 'École A');
    $item->contacts()->forceCreate(['details' => ['fonction' => 'directeur', 'nom' => 'Personne Fictive', 'accord' => true, 'whatsapp' => '242060000099']]);
    config(['espaces.tuiles_url' => 'https://tuiles.exemple.test/congo.pmtiles']);
    $reponse = $this->get(route('admin.signalements.examiner', $item))->assertOk()->assertDontSee('242060000099')->assertDontSee('Personne Fictive')->assertDontSee($this->relais->name)->assertDontSee($this->relais->email);
    expect($reponse->headers->get('Content-Security-Policy'))->toContain("connect-src 'self' https://tuiles.exemple.test;");
    expect($this->get(route('admin.signalements.index'))->assertDontSee('242060000099')->headers->get('Content-Security-Policy'))->not->toContain('tuiles.exemple.test');
});
