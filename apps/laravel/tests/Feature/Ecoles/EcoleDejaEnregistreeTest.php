<?php

use App\Actions\Ecoles\RecevoirSignalement;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->agent = agentInterne('decideur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

/** @param array<string,mixed> $champs */
function ecoleConnue(string $nom, string $ville = 'Pointe-Noire', ?string $quartier = 'Tié-Tié', array $champs = []): Campus
{
    static $numero = 730000;
    $site = Campus::factory()->publiee()->for(Institution::factory()->create(['name' => $nom, 'kind' => 'privee']))->create();
    $numero++;
    $site->forceFill($champs + ['city' => $ville, 'district' => $quartier, 'public_number' => $numero, 'public_slug' => 'ecole-'.$numero])->save();

    return $site;
}

/** @param array<string,mixed> $champs
 * @return array<string,mixed>
 */
function nouvelleEcole(string $nom, array $champs = []): array
{
    return $champs + ['nom' => $nom, 'type' => 'privee', 'ville' => 'Pointe-Noire', 'quartier' => '', 'source_label' => 'Répertoire fictif'];
}

/** Les choix proposés à l'écran, dans l'ordre.
 * @return list<string>
 */
function reponsesProposees(TestResponse $page): array
{
    $choix = [];
    foreach (HTMLDocument::createFromString($page->assertOk()->getContent(), LIBXML_NOERROR)->querySelectorAll('#proches [name="reponse"]') as $radio) {
        $choix[] = (string) $radio->getAttribute('value');
    }

    return $choix;
}

/** @param array<string,mixed> $champs */
function releveDe(string $nom, array $champs = []): SchoolReport
{
    Role::Relais->preparer();
    $relais = User::factory()->create();
    $relais->assignRole('relais');

    return app(RecevoirSignalement::class)->terrain($relais, $relais->id, $champs + ['id' => (string) Str::uuid(), 'type' => 'releve', 'prisLe' => now()->toIso8601String(),
        'nomEnseigne' => $nom, 'typeEcole' => 'privee', 'niveaux' => ['primaire'], 'position' => ['latitude' => -4.8169, 'longitude' => 11.8954],
        'numeroEnseigne' => null, 'direction' => 'vue', 'vusSurPlace' => [], 'formationsVues' => []]);
}

test('une autre écriture du même nom est montrée avant toute création', function (string $nom, array $champs = []) {
    $connue = ecoleConnue('École des Tourterelles');
    $page = $this->from(route('admin.catalogue.ajouter'))->followingRedirects()->post(route('admin.catalogue.creer'), nouvelleEcole($nom, $champs));

    expect(Institution::count())->toBe(1)->and(reponsesProposees($page))->toBe(['meme:'.$connue->id, 'site:'.$connue->id, 'autre']);
    $page->assertSeeText('École des Tourterelles')->assertSeeText('Tié-Tié, Pointe-Noire')->assertSeeText('nº '.$connue->public_number)->assertSeeText('En ligne')
        // Rien de ce qui a été saisi n'est à retaper.
        ->assertSee('value="'.$nom.'"', false)->assertSee('value="Répertoire fictif"', false);
    expect(substr_count($page->getContent(), 'Rien n’est'))->toBe(1)->and(substr_count($page->getContent(), 'Nom de l’école</label>'))->toBe(1);
})->with([
    'sans accent, au singulier' => ['Ecole Tourterelle'],
    'sans le mot école' => ['Les Tourterelles'],
    'mots dans le désordre, en majuscules' => ['TOURTERELLES ECOLE'],
    'groupe scolaire' => ['Groupe scolaire des Tourterelles'],
    'une faute de frappe' => ['École des Tourterèles'],
    'un niveau de plus' => ['École primaire Les Tourterelles'],
    'ville abrégée' => ['Collège Tourterelles', ['ville' => 'PNR']],
    'une autre ville' => ['Les Tourterelles', ['ville' => 'Dolisie']],
]);

test('les trois écritures d’une même école se reconnaissent entre elles', function () {
    $this->post(route('admin.catalogue.creer'), nouvelleEcole('École les Palmiers'))->assertSessionHasNoErrors();
    foreach (['Ecole Palmiers', 'Les Palmiers'] as $nom) {
        $this->post(route('admin.catalogue.creer'), nouvelleEcole($nom))->assertSessionHasErrors('reponse');
    }
    expect(Institution::count())->toBe(1);
});

test('une école sans ressemblance se crée en une étape', function (string $nom, string $ville) {
    ecoleConnue('École des Tourterelles');
    ecoleConnue('Collège Alpha 001', 'Dolisie', null);
    ecoleConnue('École primaire de Tié-Tié');
    $this->post(route('admin.catalogue.creer'), nouvelleEcole($nom, ['ville' => $ville]))->assertSessionHasNoErrors();
    expect(Institution::count())->toBe(4)->and(Activity::where('event', 'ecole_distincte')->count())->toBe(0);
})->with([
    'un autre nom' => ['École des Manguiers', 'Pointe-Noire'],
    'un numéro différent' => ['Collège Alpha 002', 'Dolisie'],
    'seuls le niveau et le quartier se ressemblent' => ['Lycée de Tié-Tié', 'Pointe-Noire'],
    'un nom seulement proche, dans une autre ville' => ['Tourterelles du Rond-point', 'Dolisie'],
]);

test('« C’est la même » ouvre la fiche existante sans rien créer', function () {
    $connue = ecoleConnue('École des Tourterelles');
    $this->followingRedirects()->post(route('admin.catalogue.creer'), nouvelleEcole('Ecole Tourterelle', ['reponse' => 'meme:'.$connue->id]))
        ->assertOk()->assertSee('class="tete-dossier"', false)->assertSeeText('École des Tourterelles')->assertSeeText('Rien n’a été créé');
    expect(Institution::count())->toBe(1)->and(Campus::count())->toBe(1);
});

test('« Un autre lieu de cette école » mène à l’ajout, déjà rempli', function () {
    $connue = ecoleConnue('École des Tourterelles');
    $page = $this->followingRedirects()->post(route('admin.catalogue.creer'), nouvelleEcole('Ecole Tourterelle', ['quartier' => 'Loandjili', 'reponse' => 'site:'.$connue->id]));
    $formulaire = HTMLDocument::createFromString($page->assertOk()->assertSeeText('Ajoute un lieu à École des Tourterelles')->getContent(), LIBXML_NOERROR);
    expect($formulaire->querySelector('#ajouter [name="institution_id"]')?->getAttribute('value'))->toBe($connue->institution_id)
        ->and($formulaire->querySelector('#quartier')->getAttribute('value'))->toBe('Loandjili')
        ->and($formulaire->querySelector('#source_label')->getAttribute('value'))->toBe('Répertoire fictif')->and(Campus::count())->toBe(1);

    $ajout = ['institution_id' => $connue->institution_id, 'ville' => 'Pointe-Noire'];
    // Un site de l'école est déjà dans cette ville, et le quartier manque : il faut répondre.
    $this->post(route('admin.catalogue.creer'), $ajout)->assertSessionHasErrors('reponse');
    $this->post(route('admin.catalogue.creer'), $ajout + ['quartier' => 'Loandjili'])->assertSessionHasNoErrors();
    expect(Institution::count())->toBe(1)->and($connue->institution->campuses()->count())->toBe(2);
});

test('« Non » demande une raison, la garde sans donnée personnelle, et ne crée qu’une école', function () {
    $connue = ecoleConnue('École des Tourterelles');
    $url = route('admin.catalogue.creer');
    $envoi = nouvelleEcole('Les Tourterelles', ['ville' => 'Dolisie', 'reponse' => 'autre', 'vues' => [$connue->id]]);
    foreach (['', '  ', 'Appeler le 06 000 00 10', 'écrire à direction@example.test'] as $raison) {
        $page = $this->from(route('admin.catalogue.ajouter'))->followingRedirects()->post($url, $envoi + ['raison' => $raison]);
        expect(reponsesProposees($page))->toContain('autre');
    }
    expect(Institution::count())->toBe(1);

    $this->post($url, $envoi + ['raison' => 'Deux villes, deux directions depuis 2026-2027'])->assertSessionHasNoErrors();
    $this->post($url, $envoi + ['raison' => 'Deux villes, deux directions depuis 2026-2027'])->assertSessionHasErrors('nom');
    $site = Campus::query()->whereKeyNot($connue->id)->sole();
    $trace = Activity::where('event', 'ecole_distincte')->sole();
    expect(Institution::count())->toBe(2)->and($trace->subject_id)->toBe($site->id)->and($trace->causer_id)->toBe($this->agent->id)
        ->and($trace->properties->all())->toBe(['raison' => 'Deux villes, deux directions depuis 2026-2027', 'fiches' => [$connue->id]]);
    $this->get(route('admin.catalogue.site', $site))->assertOk()->assertSeeText('Deux villes, deux directions depuis 2026-2027');
});

test('le même nom au même lieu ne se crée jamais, même si la fiche connue vient d’une reprise', function () {
    $connue = ecoleConnue('École des Tourterelles');
    expect($connue->registration_key)->toBeNull();
    $reponse = ['reponse' => 'autre', 'raison' => 'Une autre école', 'vues' => [$connue->id]];

    $page = $this->from(route('admin.catalogue.ajouter'))->followingRedirects()
        ->post(route('admin.catalogue.creer'), nouvelleEcole('ECOLE DES TOURTERELLES', ['quartier' => 'Tie-Tie'] + $reponse));
    $page->assertSeeText('Le nom et le lieu sont exactement les mêmes.');
    expect(reponsesProposees($page))->toBe(['meme:'.$connue->id, 'site:'.$connue->id]);

    $releve = releveDe('École des Tourterelles', ['position' => null]);
    $this->post(route('admin.signalements.decider', $releve), ['revision' => 1, 'geste' => 'creer', 'message' => 'Merci', 'nom' => 'École des Tourterelles',
        'type' => 'privee', 'ville' => 'Pointe-Noire', 'quartier' => 'Tié-Tié', 'cycles' => ['primaire']] + $reponse)->assertSessionHasErrors('reponse');
    expect(Institution::count())->toBe(1)->and($releve->refresh()->status)->toBe('soumis');
});

test('un type oublié se demande avec les mots de l’écran', function () {
    $this->post(route('admin.catalogue.creer'), nouvelleEcole('', ['type' => '']))->assertSessionHasErrors([
        'nom' => 'Écris le nom de l’école.', 'type' => 'Choisis le type d’école.',
    ]);
});

test('un appel direct qui saute l’écran reçoit la même liste', function () {
    $connue = ecoleConnue('École des Tourterelles');
    $envoi = nouvelleEcole('Ecole Tourterelle', ['reponse' => 'autre', 'raison' => 'Aucun rapport']);
    $refus = $this->postJson(route('admin.catalogue.creer'), $envoi)->assertUnprocessable()->json('errors.reponse');
    expect($refus)->toHaveCount(2)->and($refus[1])->toContain('École des Tourterelles', 'Pointe-Noire', (string) $connue->public_number, 'en ligne')
        ->and(Institution::count())->toBe(1);
    // Une fiche créée entre l'écran et la réponse se compare elle aussi.
    $autre = ecoleConnue('Tourterelles');
    $this->post(route('admin.catalogue.creer'), $envoi + ['vues' => [$connue->id]])->assertSessionHasErrors('reponse');
    $this->post(route('admin.catalogue.creer'), $envoi + ['vues' => [$connue->id, $autre->id]])->assertSessionHasNoErrors();
});

test('depuis un relevé, la position et le numéro font reconnaître l’école sous un autre nom', function () {
    $voisine = ecoleConnue('Institut Mandela', 'Pointe-Noire', 'Tié-Tié', ['latitude' => -4.8178, 'longitude' => 11.8954]);
    ecoleConnue('École des Manguiers', 'Pointe-Noire', 'Tié-Tié', ['latitude' => -4.8269, 'longitude' => 11.8954]);
    $parNumero = ecoleConnue('École du Fleuve', 'Brazzaville', 'Bacongo', ['signboard_phone' => '242060000010']);
    $releve = releveDe('École La Colombe', ['numeroEnseigne' => '06 000 00 10']);

    $page = $this->get(route('admin.signalements.examiner', $releve));
    expect(reponsesProposees($page))->toBe(['meme:'.$parNumero->id, 'site:'.$parNumero->id, 'meme:'.$voisine->id, 'site:'.$voisine->id, 'autre']);
    $proches = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('#proches')->textContent;
    expect($proches)->toContain('À 100 m')->toContain('Même numéro')->not->toContain('000 00 10')->not->toContain('0600000');
});

test('le numéro de la direction gardé avec un relevé rapproche aussi, sans être montré', function () {
    $connue = ecoleConnue('École du Fleuve', 'Brazzaville', 'Bacongo');
    $contact = ['fonction' => 'directeur', 'nom' => 'Personne Fictive', 'accord' => true, 'whatsapp' => '242060000077'];
    $ancien = releveDe('École du Fleuve', ['position' => null]);
    $ancien->contacts()->forceCreate(['details' => $contact]);
    $ancien->forceFill(['campus_id' => $connue->id, 'status' => 'rattache'])->save();
    $releve = releveDe('École La Colombe', ['position' => null]);
    $releve->contacts()->forceCreate(['details' => $contact]);

    $page = $this->get(route('admin.signalements.examiner', $releve))->assertSeeText('Même numéro')->assertDontSee('060000077')->assertDontSee('Personne Fictive');
    expect(reponsesProposees($page))->toBe(['meme:'.$connue->id, 'site:'.$connue->id, 'autre']);
});

test('depuis un relevé, chaque réponse mène au bon geste', function () {
    $connue = ecoleConnue('École des Tourterelles');
    $releve = releveDe('Ecole Tourterelle', ['position' => null]);
    $url = route('admin.signalements.decider', $releve);
    $saisie = ['revision' => 1, 'geste' => 'creer', 'message' => 'Merci', 'nom' => 'Ecole Tourterelle', 'type' => 'privee', 'ville' => 'Dolisie', 'repere' => 'Portail vert', 'cycles' => ['primaire']];
    $this->get(route('admin.signalements.examiner', $releve))->assertSeeText('Comparer avec sa fiche, sans rien créer')->assertDontSeeText('Ouvrir sa fiche');

    // La ville peut manquer : dire « la même » n'en a pas besoin.
    $this->followingRedirects()->post($url, ['ville' => '', 'reponse' => 'meme:'.$connue->id] + $saisie)->assertOk()->assertSeeText('Rattacher à cette fiche')->assertSee('value="'.$connue->id.'"', false);
    $ajout = $this->followingRedirects()->post($url, ['reponse' => 'site:'.$connue->id] + $saisie)->assertOk()->assertSeeText('Ajouter un lieu à École des Tourterelles');
    $formulaire = HTMLDocument::createFromString($ajout->getContent(), LIBXML_NOERROR);
    expect($formulaire->querySelector('#fiche-ville')->getAttribute('value'))->toBe('Dolisie')->and($formulaire->querySelector('#fiche-repere')->getAttribute('value'))->toBe('Portail vert')
        ->and($formulaire->querySelector('#fiche [name="cycles[]"][value="primaire"]')->hasAttribute('checked'))->toBeTrue()
        ->and($releve->refresh()->status)->toBe('soumis')->and(Campus::count())->toBe(1);

    $this->post($url, $saisie + ['compare' => '1'])->assertSessionHasErrors('reponse');
    $this->post($url, $saisie + ['reponse' => 'autre', 'vues' => [$connue->id]])->assertSessionHasErrors('raison');
    $this->post($url, $saisie + ['reponse' => 'autre', 'vues' => [$connue->id], 'raison' => 'Une autre ville'])->assertSessionHasNoErrors();
    expect($releve->refresh()->status)->toBe('rattache')->and(Institution::count())->toBe(2)
        ->and(Activity::where('event', 'ecole_distincte')->sole()->subject_id)->toBe($releve->campus_id);
});

test('l’écran montre cinq écoles au plus, les plus proches d’abord, avec leur photo d’enseigne', function () {
    foreach (['Dolisie', 'Ouesso', 'Sibiti', 'Owando', 'Impfondo'] as $ville) {
        ecoleConnue('École des Tourterelles', $ville, null);
    }
    $ici = ecoleConnue('Les Tourterelles');
    $media = CampusMedia::factory()->for($ici)->create(['kind' => 'signboard']);
    $page = $this->from(route('admin.catalogue.ajouter'))->followingRedirects()->post(route('admin.catalogue.creer'), nouvelleEcole('Ecole Tourterelle'));
    $reponses = reponsesProposees($page);
    expect($reponses)->toHaveCount(11)->and($reponses[0])->toBe('meme:'.$ici->id);
    $page->assertSee(route('annuaire.media', [$ici->public_number, $media->refresh()->public_code, 'vignette']));

    // Un brouillon n'a pas de photo publique : celle du relevé, servie à l'administration seulement.
    $brouillon = ecoleConnue('École des Manguiers', champs: ['publication' => 'brouillon']);
    $releve = releveDe('École des Manguiers', ['position' => null]);
    $releve->forceFill(['campus_id' => $brouillon->id, 'status' => 'rattache'])->save();
    $photo = $releve->photos()->forceCreate(['role' => 'signboard', 'path' => 'releves/enseigne.webp', 'mime' => 'image/webp', 'size' => 10,
        'width' => 1200, 'height' => 800, 'taken_at' => now(), 'subjects' => [], 'sha256' => str_repeat('a', 64)]);
    $this->from(route('admin.catalogue.ajouter'))->followingRedirects()->post(route('admin.catalogue.creer'), nouvelleEcole('Les Manguiers'))
        ->assertSee(route('admin.signalements.photo', [$releve, $photo]));
});

test('comparer avec trois cents écoles reste rapide et ne dépend pas de leur nombre', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson(route('admin.catalogue.creer'), nouvelleEcole('Ecole Tourterelle'))->assertUnprocessable();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ecoleConnue('École des Tourterelles');
    $seule = $compter();
    foreach (range(1, 300) as $rang) {
        ecoleConnue('Collège Alpha '.sprintf('%03d', $rang), 'Pointe-Noire', null, ['latitude' => -4.7 - $rang / 1000, 'longitude' => 11.9]);
    }
    expect($compter())->toBe($seule);
});
