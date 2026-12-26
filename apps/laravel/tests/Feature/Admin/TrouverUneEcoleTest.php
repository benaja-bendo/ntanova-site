<?php

use App\Actions\Pages\PresenterSite;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\Institution;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/demandes.php';

beforeEach(function () {
    $this->agent = agentInterne('fondateur');
});

/** @param array<string,mixed> $champs */
function ecoleNommee(string $nom, array $champs = []): Campus
{
    return ecoleATraiter(['institution_id' => Institution::factory()->create(['name' => $nom, 'kind' => 'privee'])->id] + $champs);
}

/** @param array<string,mixed> $adresse */
function listeDesEcoles(array $adresse = []): HTMLDocument
{
    return HTMLDocument::createFromString(ouvrirEnInterne(test()->agent, route('admin.catalogue.index', $adresse))->assertOk()->getContent(), LIBXML_NOERROR);
}

/** @return list<string> Les noms lus, dans l'ordre. */
function nomsLus(HTMLDocument $page): array
{
    return array_map(fn ($nom): string => trim($nom->textContent), iterator_to_array($page->querySelectorAll('[data-ecole] strong')));
}

/** @return array<string,mixed> Ce que le formulaire enverrait, son jeton compris. */
function saisieAjout(HTMLDocument $page, array $champs = []): array
{
    return $champs + ['nom' => 'Collège du Fleuve', 'type' => 'privee', 'ville' => 'Brazzaville', 'envoi' => $page->querySelector('[name="envoi"]')->getAttribute('value')];
}

test('une école se retrouve par son nom, son quartier ou son numéro, dans n’importe quel ordre', function (string $recherche) {
    ecoleNommee('Centre linguistique Les Palmiers', ['city' => 'Brazzaville', 'district' => 'Moungali', 'public_number' => 760001, 'public_slug' => 'palmiers-760001']);
    ecoleNommee('Institut Mandela', ['public_number' => 760002, 'public_slug' => 'mandela-760002']);
    expect(nomsLus(listeDesEcoles(['recherche' => $recherche])))->toBe(['Centre linguistique Les Palmiers']);
})->with(['palmiers', 'PALMIERS centre', 'École les Palmiers', 'palmier', 'moungali', 'Palmiers Brazzaville', 'palmiers bzv', '760001', 'nº 760001', 'Palmiers 760001']);

test('l’écran sert d’abord à retrouver : un champ, quatre filtres, puis les écoles de A à Z', function () {
    foreach (['Zénith', 'École des Tourterelles', 'Étoile'] as $nom) {
        ecoleNommee($nom);
    }
    $page = listeDesEcoles();
    expect(nomsLus($page))->toBe(['École des Tourterelles', 'Étoile', 'Zénith'])
        ->and($page->querySelectorAll('main form')->length)->toBe(1)
        ->and(array_map(fn ($a): string => trim($a->textContent), iterator_to_array($page->querySelectorAll('[aria-label="Filtrer les écoles"] a'))))->toBe(['Toutes', 'En ligne', 'Brouillons', 'Sans horaires', 'Sans compte'])
        ->and(texteDe($page))->toContain('3 lieux')->not->toContain('publiee')->not->toContain('mandat')->not->toContain('Libellé');
    // Les filtres rares restent à un appui, et se voient quand ils servent.
    expect($page->querySelector('#filtres-rares')->hasAttribute('open'))->toBeFalse()
        ->and(listeDesEcoles(['statut' => 'retiree'])->querySelector('#filtres-rares')->hasAttribute('open'))->toBeTrue();
});

test('chaque ligne dit le lieu, l’état et ce qui manque, avec la règle du dossier', function () {
    $complete = ecoleNommee('A complète', ['shifts' => ['matin'], 'signboard_phone' => '242060000001']);
    CampusCycle::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    CampusMedia::factory()->create(['campus_id' => $complete->id, 'kind' => 'cover']);
    $accord = ecoleNommee('B accord');
    accordATraiter('constate', ['campus_id' => $accord->id, 'section' => 'telephone', 'payload' => ['numero' => '+242060000002', 'fin' => null]]);
    $retrait = ecoleNommee('C retrait', ['signboard_phone' => '242060000003']);
    rubriqueATraiter('envoyee', ['site' => $retrait, 'section' => 'telephone', 'operation' => 'retirer', 'urgent' => true, 'target_key' => '+242060000003', 'payload' => []]);
    $fini = ecoleNommee('D accord fini', ['public_phone' => '242060000004', 'public_phone_agreed_on' => '2026-01-05']);
    accordATraiter('constate', ['campus_id' => $fini->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => '2020-01-01']]);
    $brouillon = Campus::factory()->brouillon()->for(Institution::factory()->create(['name' => 'E brouillon']))->create(['city' => 'Dolisie']);
    $retiree = ecoleNommee('F retirée', ['publication' => 'retiree', 'retired_at' => now()]);

    // Ce que la page publique montre vraiment, école par école.
    $sites = Campus::query()->with('institution')->get();
    $absents = app(RubriquesDuDossier::class)->absentsParSite($sites);
    foreach ($sites->where('publication', '!=', Publication::Retiree) as $site) {
        $publique = app(PresenterSite::class)->handle($site->fresh('institution'), []);
        expect(in_array('contact', $absents[$site->id], true))->toBe($publique['telephone'] === null, $site->institution->name)
            ->and(in_array('photo', $absents[$site->id], true))->toBe($publique['couverture'] === null, $site->institution->name);
    }
    $lignes = [];
    foreach (listeDesEcoles()->querySelectorAll('[data-ecole]') as $ligne) {
        $lignes[] = trim((string) preg_replace('/\s+/u', ' ', $ligne->textContent));
    }
    expect($lignes[0])->toContain('Tié-Tié, Pointe-Noire', 'nº '.$complete->public_number, 'En ligne')->not->toContain('Il manque')
        ->and($lignes[1])->toContain('Il manque : horaires, prix, photo')->not->toContain('numéro,')
        ->and($lignes[2])->toContain('numéro')->and($lignes[3])->toContain('Il manque : horaires, prix, photo')
        ->and($lignes[4])->toContain('Dolisie', 'Brouillon', 'Il manque : horaires, prix, numéro, photo')
        ->and($lignes[5])->toContain('Retirée')->not->toContain('Il manque');
    expect($retiree->exists && $brouillon->exists)->toBeTrue();
});

test('vingt écoles ne coûtent pas une lecture de plus que deux', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        listeDesEcoles();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $i) {
        ecoleNommee('École '.$i, ['signboard_phone' => '24206000000'.$i]);
    }
    $compter();
    $peu = $compter();
    foreach (range(3, 24) as $i) {
        $site = ecoleNommee('École '.$i, ['signboard_phone' => '2420600000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        accordATraiter('constate', ['campus_id' => $site->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => null]]);
    }
    expect($compter())->toBe($peu)->and($peu)->toBeLessThan(25);
});

test('chaque ligne dit d’abord ce que le filtre cherche, et l’écran dit quand seules les pages en ligne comptent', function (string $liste, string $manque, ?string $dit) {
    $site = ecoleNommee('Étoile');
    $site->update(['publication' => 'publiee', 'latitude' => null, 'longitude' => null]);
    $site->cycles()->delete();
    $page = listeDesEcoles(['liste' => $liste]);
    expect(nomsLus($page))->toBe(['Étoile'])
        ->and(preg_replace('/\s+/u', ' ', $page->querySelector('[data-ecole] .ligne-etat')->textContent))->toContain('Il manque : '.$manque);
    $dit ? expect(texteDe($page))->toContain($dit) : expect(texteDe($page))->not->toContain('Pages en ligne');
})->with([
    'position' => ['position', 'position sur la carte', 'Pages en ligne absentes de la carte'],
    'niveau' => ['cycle', 'niveau d’enseignement', 'Écoles sans niveau d’enseignement'],
    'compte' => ['compte', 'compte', null],
    'horaires' => ['horaires', 'horaires', 'Pages en ligne sans horaires'],
]);

test('« Sans compte » suit la règle du dossier, un accès suspendu reste un compte', function () {
    ecoleNommee('Sans personne');
    SchoolMembership::factory()->directeurDuSite(ecoleNommee('Avec direction'))->create();
    SchoolMembership::factory()->directeurEtablissement(ecoleNommee('Tout établissement')->institution)->create();
    SchoolMembership::factory()->directeurDuSite(ecoleNommee('Accès retiré'))->create()->forceFill(['revoked_at' => now(), 'status' => 'retire'])->save();
    ecoleNommee('Page retirée', ['publication' => 'retiree', 'retired_at' => now()]);
    expect(nomsLus(listeDesEcoles(['liste' => 'compte'])))->toBe(['Accès retiré', 'Sans personne']);
});

test('l’adresse garde la recherche, le filtre et la page, à l’aller comme au retour du dossier', function () {
    foreach (range(1, 25) as $i) {
        $sites[$i] = ecoleNommee(sprintf('École Baobab %02d', $i));
    }
    $page = listeDesEcoles(['recherche' => 'baobab', 'liste' => 'horaires', 'page' => 2]);
    expect(nomsLus($page))->toBe(['École Baobab 21', 'École Baobab 22', 'École Baobab 23', 'École Baobab 24', 'École Baobab 25'])
        ->and((string) $page->querySelector('.pages-liste')?->textContent)->toContain('Page 2 sur 2')
        ->and($page->querySelector('.pages-liste a[rel="prev"]')->getAttribute('href'))->toContain('recherche=baobab', 'liste=horaires', 'page=1')
        ->and($page->querySelector('main [name="recherche"]')->getAttribute('value'))->toBe('baobab')
        ->and($page->querySelector('form [name="liste"]')->getAttribute('value'))->toBe('horaires');
    foreach ($page->querySelectorAll('.filtres a') as $filtre) {
        expect($filtre->getAttribute('href'))->toContain('recherche=baobab')->not->toContain('page=');
    }
    $dossier = HTMLDocument::createFromString(ouvrirEnInterne($this->agent, $page->querySelector('[data-ecole]')->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($dossier->querySelector('.retour-a-traiter a')->getAttribute('href'))
        ->toBe(route('admin.catalogue.index', ['recherche' => 'baobab', 'liste' => 'horaires', 'page' => 2]).'#ecole-'.$sites[21]->id)
        ->and($page->querySelector('[id="ecole-'.$sites[21]->id.'"]'))->not->toBeNull();
});

test('une recherche sans résultat propose d’ajouter l’école avec ce nom, et montre un nom voisin', function () {
    ecoleNommee('École des Tourterelles');
    $page = listeDesEcoles(['recherche' => 'Tourterèles']);
    expect(nomsLus($page))->toBe(['École des Tourterelles'])->and(texteDe($page))->toContain('Aucune école ne porte ce nom')->toContain('Un nom proche');
    $page = listeDesEcoles(['recherche' => 'Collège du Fleuve']);
    $ajout = $page->querySelector('.vide-suite a.action');
    expect(nomsLus($page))->toBe([])->and(trim($ajout->textContent))->toBe('Ajouter « Collège du Fleuve »');
    $formulaire = HTMLDocument::createFromString(ouvrirEnInterne($this->agent, $ajout->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($formulaire->querySelector('[name="nom"]')->getAttribute('value'))->toBe('Collège du Fleuve')
        ->and($formulaire->querySelector('.retour-a-traiter a')->getAttribute('href'))->toBe(route('admin.catalogue.index', ['recherche' => 'Collège du Fleuve']));
    // Un filtre cache peut-être l'école : on le dit avant de proposer d'en créer une autre. Un numéro n'est pas un nom.
    $page = listeDesEcoles(['recherche' => 'tourterelles', 'statut' => 'brouillon']);
    expect($page->querySelector('.vide-suite a')->getAttribute('href'))->toBe(route('admin.catalogue.index', ['recherche' => 'tourterelles']));
    expect(listeDesEcoles(['recherche' => '999999'])->querySelector('.vide-suite a.action')->getAttribute('href'))->not->toContain('nom=');
});

test('ajouter tient en quatre champs, et mène au dossier qui dit par où commencer', function () {
    $page = HTMLDocument::createFromString(ouvrirEnInterne($this->agent, route('admin.catalogue.ajouter', ['ecoles' => ['recherche' => 'fleuve']]))->assertOk()->getContent(), LIBXML_NOERROR);
    $visibles = array_filter(iterator_to_array($page->querySelectorAll('#ajouter :is(input,select,textarea):not([type="hidden"])')), fn ($champ): bool => $champ->closest('details') === null);
    expect(array_values(array_map(fn ($champ): string => (string) $champ->getAttribute('name'), $visibles)))->toBe(['nom', 'type', 'ville', 'quartier'])
        ->and((string) $page->querySelector('main')?->textContent)->not->toContain('Libellé')->not->toContain('mandat')->not->toContain('ce site')->not->toContain('du site');

    $envoi = saisieAjout($page);
    $reponse = $this->post($page->querySelector('#ajouter')->getAttribute('action'), $envoi)->assertSessionHasNoErrors();
    $site = Campus::query()->sole();
    $reponse->assertRedirect(route('admin.catalogue.site', ['site' => $site, 'ecoles' => ['recherche' => 'fleuve']]));
    $dossier = HTMLDocument::createFromString($this->get($reponse->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect(texteDe($dossier))->toContain('École ajoutée : Collège du Fleuve. Les familles ne la voient pas encore.')
        ->and(trim($dossier->querySelector('[data-principal] a')->textContent))->toBe('Ajouter les niveaux')
        ->and($dossier->querySelector('.retour-a-traiter a')->getAttribute('href'))->toStartWith(route('admin.catalogue.index', ['recherche' => 'fleuve']));

    // Le même envoi une deuxième fois rend le même dossier. Un écran rouvert avec un autre nom ajoute bien l'autre école.
    $this->post(route('admin.catalogue.creer'), $envoi)->assertSessionHasNoErrors()->assertRedirect(route('admin.catalogue.site', $site));
    expect(Campus::count())->toBe(1);
    $this->post(route('admin.catalogue.creer'), ['nom' => 'Lycée des Rapides'] + $envoi)->assertSessionHasNoErrors();
    expect(Campus::count())->toBe(2)->and(Institution::count())->toBe(2);
});

test('un nouveau lieu se rattache à son école, même quand elle n’en a encore aucun', function () {
    $connue = ecoleNommee('École des Tourterelles');
    $vide = Institution::factory()->create(['name' => 'Institut sans lieu', 'kind' => 'privee']);
    SchoolMembership::factory()->directeurEtablissement($connue->institution)->create();
    $lire = fn (array $adresse = []): HTMLDocument => HTMLDocument::createFromString(ouvrirEnInterne($this->agent, route('admin.catalogue.ajouter', $adresse))->assertOk()->getContent(), LIBXML_NOERROR);

    // Sans rien chercher : les écoles enregistrées sans aucun lieu, qu'aucune liste ne montrerait.
    expect($lire()->querySelector('#autre-lieu')->textContent)->toContain('Institut sans lieu')->not->toContain('Tourterelles');
    $page = $lire(['recherche_ecole' => 'tourterelles']);
    expect($page->querySelector('#autre-lieu')->hasAttribute('open'))->toBeTrue();
    $page = $lire(['ecole' => $connue->institution_id]);
    expect(trim($page->querySelector('h1')->textContent))->toBe('Ajouter un lieu')->and(texteDe($page))->toContain('École des Tourterelles')->toContain('a déjà accès à toute l’école')
        ->and($page->querySelector('[name="nom"]'))->toBeNull()->and($page->querySelector('[name="portee"]')->hasAttribute('checked'))->toBeFalse();
    $envoi = saisieAjout($page, ['nom' => null, 'type' => null, 'institution_id' => $connue->institution_id]);
    $this->post(route('admin.catalogue.creer'), $envoi)->assertSessionHasErrors('portee');
    $this->post(route('admin.catalogue.creer'), $envoi + ['portee' => '1'])->assertSessionHasNoErrors();
    expect($connue->institution->campuses()->count())->toBe(2)->and($lire(['ecole' => $vide->id])->querySelector('[name="portee"]'))->toBeNull();
});

test('ajouter reste réservé à qui pouvait déjà créer', function () {
    foreach (['fondateur' => 200, 'administrateur' => 200, 'decideur' => 200, 'relecteur' => 403, 'publication' => 403, 'gestionnaire_acces' => 403, 'assistance' => 403] as $role => $statut) {
        foreach (['admin.catalogue.index', 'admin.catalogue.ajouter'] as $route) {
            expect(ouvrirEnInterne(agentInterne($role), route($route))->getStatusCode())->toBe($statut, $role.' '.$route);
        }
    }
});

test('« Préparer de nouveau » reprend la source, la référence et la raison déjà écrites', function () {
    $item = premiereATraiter('preparee');
    $item->forceFill(['source_origin' => 'institutionnel', 'source_label' => 'Registre fictif', 'source_reference' => 'REF-12', 'source_date' => '2026-12-01', 'scope_note' => 'Nom et ville vérifiés', 'reason' => 'Vue dans le registre'])->save();
    $item->campus->increment('page_version');
    $page = HTMLDocument::createFromString(ouvrirEnInterne($this->agent, route('admin.catalogue.publier.voir', $item->campus))->assertOk()->getContent(), LIBXML_NOERROR);
    $lu = fn (string $nom): ?string => $page->querySelector('#preparer [name="'.$nom.'"]')->getAttribute('value');
    expect($lu('source_label'))->toBe('Registre fictif')->and($lu('source_reference'))->toBe('REF-12')->and($lu('source_date'))->toBe('2026-12-01')->and($lu('scope_note'))->toBe('Nom et ville vérifiés')
        ->and(trim($page->querySelector('#preparer [name="reason"]')->textContent))->toBe('Vue dans le registre')
        ->and($page->querySelector('#preparer [name="source_origin"] option[selected]')->getAttribute('value'))->toBe('institutionnel');
    expect(CampusPublicationProposal::count())->toBe(1);
});

test('la source écrite en ajoutant l’école n’est pas redemandée pour sa première page', function () {
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))->post(route('admin.catalogue.creer'), ['nom' => 'Collège du Fleuve', 'type' => 'privee', 'ville' => 'Brazzaville',
        'source_origin' => 'institutionnel', 'source_label' => 'Registre fictif', 'source_reference' => 'REF-13'])->assertSessionHasNoErrors();
    $page = HTMLDocument::createFromString(ouvrirEnInterne($this->agent, route('admin.catalogue.publier.voir', Campus::query()->sole()))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('#preparer [name="source_label"]')->getAttribute('value'))->toBe('Registre fictif')
        ->and($page->querySelector('#preparer [name="source_reference"]')->getAttribute('value'))->toBe('REF-13');
});
