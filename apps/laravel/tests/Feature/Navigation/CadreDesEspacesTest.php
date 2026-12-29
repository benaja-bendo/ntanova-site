<?php

use App\Enums\PermissionInterne;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Navigation\Cadre;
use Dom\HTMLDocument;
use Dom\Node;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

function documentDuCadre(TestResponse $reponse): HTMLDocument
{
    return HTMLDocument::createFromString($reponse->assertOk()->getContent(), LIBXML_NOERROR);
}

/** @return array<string, array{url: string, courant: ?string, classe: string}> */
function menuDuCadre(HTMLDocument $doc): array
{
    $menu = [];
    foreach ($doc->querySelectorAll('nav.menu-local a') as $lien) {
        $menu[trim($lien->textContent)] = ['url' => $lien->getAttribute('href'), 'courant' => $lien->getAttribute('aria-current'), 'classe' => $lien->parentElement->getAttribute('class') ?? ''];
    }

    return $menu;
}

/** @return list<string> */
function placesDuCadre(HTMLDocument $doc): array
{
    return array_map(fn ($lien) => $lien->getAttribute('href'), iterator_to_array($doc->querySelectorAll('main a.place')));
}

/** Les entrées marquées, sans « Plus », qui les remplace seulement au téléphone.
 * @param array<string, array{url: string, courant: ?string, classe: string}> $menu
 * @return array<string, string> */
function entreesCourantes(array $menu): array
{
    return array_filter(array_map(fn ($entree) => $entree['courant'], array_diff_key($menu, ['Plus' => 1])));
}

test('l’administrateur trouve ses quatre entrées, puis la gestion, sans aucun nombre deviné', function () {
    $doc = documentDuCadre(ouvrirEnInterne(agentInterne(), route('admin')));
    $menu = menuDuCadre($doc);

    expect(array_keys($menu))->toBe(['À traiter', 'Écoles', 'Relais', 'Messages', 'Publications', 'Accès', 'Historique', 'Trafic', 'Plus'])
        ->and($menu['À traiter']['courant'])->toBe('page')
        ->and(entreesCourantes($menu))->toHaveCount(1)
        ->and(array_keys(array_filter($menu, fn ($e) => ! str_contains($e['classe'], 'large'))))->toBe(['À traiter', 'Écoles', 'Relais', 'Messages', 'Plus'])
        ->and($doc->querySelector('nav.menu-local')->textContent)->not->toMatch('/\d/')
        ->and($doc->querySelectorAll('nav.menu-local h2')->length)->toBe(2)
        ->and($doc->querySelector('.bandeau'))->toBeNull();
});

test('chaque fonction interne voit seulement ce qu’elle peut ouvrir, et tout ce qu’elle peut ouvrir', function (string $role, array $attendu) {
    $agent = agentInterne($role);
    $menu = menuDuCadre(documentDuCadre(ouvrirEnInterne($agent, route('admin'))));
    expect(array_keys($menu))->toBe($attendu);

    $proposees = array_column($menu, 'url');
    foreach ($menu as $entree) {
        $proposees = [...$proposees, ...placesDuCadre(documentDuCadre(ouvrirEnInterne($agent, $entree['url'])))];
    }
    foreach (Route::getRoutes()->getRoutesByMethod()['GET'] as $route) {
        $nom = (string) $route->getName();
        if (preg_match('/^(admin|admin\..+|aide\.(acces|assistance)\..+)$/', $nom) !== 1 || $route->parameterNames() !== []) {
            continue;
        }
        $ouverte = ouvrirEnInterne($agent, route($nom))->status() === 200;
        // Ajouter une école s'ouvre depuis la liste des écoles, pas depuis un menu.
        $entree = $nom === 'admin.catalogue.ajouter' ? 'admin.catalogue.index' : $nom;
        expect(in_array(route($entree), $proposees, true))->toBe($ouverte, $nom);
    }
})->with([
    'administrateur' => ['administrateur', ['À traiter', 'Écoles', 'Relais', 'Messages', 'Publications', 'Accès', 'Historique', 'Trafic', 'Plus']],
    'relecteur' => ['relecteur', ['À traiter', 'Publications', 'Historique', 'Trafic', 'Plus']],
    'décideur' => ['decideur', ['À traiter', 'Écoles', 'Relais', 'Publications', 'Historique', 'Trafic', 'Plus']],
    'publication' => ['publication', ['À traiter', 'Publications', 'Historique', 'Trafic', 'Plus']],
    'gestionnaire des accès' => ['gestionnaire_acces', ['À traiter', 'Relais', 'Accès', 'Trafic', 'Plus']],
    'assistance' => ['assistance', ['À traiter', 'Accès', 'Trafic', 'Plus']],
]);

test('les gestes lus en une fois suivent la même règle que le contrôle de chaque page', function () {
    foreach ([...Role::cases(), null] as $role) {
        $compte = User::factory()->create();
        if ($role !== null) {
            $role->preparer();
            $compte->assignRole($role->value);
        }
        $attendus = array_values(array_filter(array_column(PermissionInterne::cases(), 'value'), fn ($geste) => $compte->peutEnInterne($geste)));
        expect($compte->gestesInternes())->toBe($attendus);
    }
    // Un droit retiré à la fonction disparaît aussi du menu.
    $relecteur = agentInterne('relecteur');
    Spatie\Permission\Models\Role::findByName('relecteur', 'web')->revokePermissionTo('interne.relire');
    expect($relecteur->peutEnInterne('relire'))->toBeFalse()->and($relecteur->gestesInternes())->toBe(['entrer']);
});

test('un groupe sans aucune page permise ne s’ouvre pas', function () {
    ouvrirEnInterne(agentInterne('relecteur'), route('admin.groupe', 'acces'))->assertForbidden();
    ouvrirEnInterne(agentInterne(), route('admin.groupe', 'plus'))->assertOk();
    $this->actingAs(User::factory()->create())->get(route('admin.groupe', 'plus'))->assertForbidden();
});

test('le menu dit où l’on est, sur chaque page de l’administration', function (string $route, string $entree, bool $dansPlus) {
    $menu = menuDuCadre(documentDuCadre(ouvrirEnInterne(agentInterne(), route($route))));
    expect(array_keys(entreesCourantes($menu)))->toBe([$entree])
        ->and($menu['Plus']['courant'])->toBe($dansPlus ? 'true' : null);
})->with([
    ['admin.catalogue.index', 'Écoles', false], ['admin.signalements.index', 'Relais', false], ['admin.relais', 'Relais', false],
    ['admin.messages.index', 'Messages', false],
    ['admin.rubriques.index', 'Publications', true], ['admin.formations.index', 'Publications', true], ['admin.relecture', 'Publications', true],
    ['admin.accords', 'Publications', true], ['admin.publication.index', 'Publications', true], ['admin.utilisateurs.index', 'Accès', true],
    ['admin.representation.index', 'Accès', true], ['admin.gouvernance.index', 'Accès', true], ['admin.invitations.index', 'Accès', true],
    ['admin.roles', 'Accès', true], ['aide.assistance.index', 'Accès', true], ['aide.acces.index', 'Accès', true],
    ['admin.historique', 'Historique', true], ['admin.trafic.index', 'Trafic', true],
]);

test('une direction a cinq entrées, qui s’ouvrent toutes, avec le nom de son école', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710201, 'public_slug' => 'les-manguiers']);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();
    $doc = documentDuCadre($this->actingAs($directeur->user)->get(route('ecole.page.espace', 710201)));
    $menu = menuDuCadre($doc);

    expect(array_keys($menu))->toBe(['Accueil', 'Page publique', 'Questions', 'Équipe', 'Plus'])
        ->and($menu['Accueil']['courant'])->toBe('page')
        ->and($doc->querySelector('nav.menu-local h2')->textContent)->toBe($site->institution->name);
    foreach ($menu as $libelle => $entree) {
        $ici = menuDuCadre(documentDuCadre($this->get($entree['url'])));
        expect($ici[$libelle]['courant'])->toBe('page')->and(array_filter(array_column($ici, 'courant')))->toHaveCount(1);
    }
    foreach (placesDuCadre(documentDuCadre($this->get($menu['Plus']['url']))) as $url) {
        if (str_contains($url, '/mon-ecole/')) {
            $this->get($url)->assertOk();
        }
    }
});

test('une personne qui tient seulement la page ne voit ni les questions ni l’équipe', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710202, 'public_slug' => 'les-pirogues']);
    $gestion = SchoolMembership::factory()->gestionnaire($site)->create();
    $menu = menuDuCadre(documentDuCadre($this->actingAs($gestion->user)->get(route('ecole.page.espace', 710202))));
    expect(array_keys($menu))->toBe(['Accueil', 'Page publique', 'Plus']);

    $plus = $this->get($menu['Plus']['url'])->assertOk();
    foreach (['Accès sur mesure', 'Inviter une personne', 'Difficultés', 'Confirmer la page'] as $absent) {
        $plus->assertDontSeeText($absent);
    }
    foreach (placesDuCadre(documentDuCadre($plus)) as $url) {
        if (str_contains($url, '/mon-ecole/')) {
            $this->get($url)->assertOk();
        }
    }
});

test('une fonction adaptée ouvre les questions sans ouvrir l’équipe', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710203, 'public_slug' => 'les-nenuphars']);
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'permissions' => ['page.consulter', 'questions.repondre']]);
    $mandat = SchoolMembership::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'role' => RoleEcole::Personnel, 'school_function_id' => $fonction->id]);
    $menu = menuDuCadre(documentDuCadre($this->actingAs($mandat->user)->get(route('ecole.page.espace', 710203))));
    expect(array_keys($menu))->toBe(['Accueil', 'Horaires', 'Questions', 'Plus']);
    foreach ($menu as $entree) {
        $this->get($entree['url'])->assertOk();
    }
});

test('avec deux écoles, chaque menu reste dans l’école ouverte et « Plus » permet d’en changer', function () {
    $compte = User::factory()->create();
    foreach ([710204 => 'premiere', 710205 => 'seconde'] as $numero => $slug) {
        $site = Campus::factory()->publiee()->create(['public_number' => $numero, 'public_slug' => $slug]);
        SchoolMembership::factory()->directeurDuSite($site)->for($compte)->create();
    }
    foreach ([710204 => 710205, 710205 => 710204] as $ouverte => $autre) {
        $doc = documentDuCadre($this->actingAs($compte)->get(route('ecole.page.hub', $ouverte)));
        foreach (menuDuCadre($doc) as $entree) {
            expect($entree['url'])->toContain((string) $ouverte)->not->toContain((string) $autre);
        }
    }
    $this->get(route('ecole.page.plus', 710204))->assertOk()->assertSeeText('Changer d’établissement')->assertSee(route('mon-compte.espaces'));
});

test('deux fonctions dans la même école : le menu garde la fonction choisie', function () {
    $compte = User::factory()->create();
    $site = Campus::factory()->publiee()->create(['public_number' => 710206, 'public_slug' => 'double']);
    SchoolMembership::factory()->directeurDuSite($site)->for($compte)->create();
    $gestion = SchoolMembership::factory()->gestionnaire($site)->for($compte)->create();
    $menu = menuDuCadre(documentDuCadre($this->actingAs($compte)->get(route('ecole.page.espace', ['numero' => 710206, 'mandat' => $gestion->id]))));
    expect(array_keys($menu))->toBe(['Accueil', 'Page publique', 'Plus']);
    foreach ($menu as $entree) {
        expect($entree['url'])->toContain('mandat='.$gestion->id);
    }
});

test('un compte sans aucun espace a ses cinq entrées, et chacune s’ouvre', function () {
    $visiteur = User::factory()->create();
    $menu = menuDuCadre(documentDuCadre($this->actingAs($visiteur)->get(route('mon-compte'))));
    // « Plus » n'existe qu'au téléphone, où il remplace le profil et l'aide : jamais plus de cinq entrées dans la barre.
    expect(array_keys($menu))->toBe(['Accueil', 'Messages', 'Demandes', 'Espaces', 'Profil et sécurité', 'Aide', 'Plus'])
        ->and(array_keys(array_filter($menu, fn ($e) => $e['classe'] !== 'large')))->toBe(['Accueil', 'Messages', 'Demandes', 'Espaces', 'Plus']);
    foreach (array_diff_key($menu, ['Plus' => 1]) as $libelle => $entree) {
        $ouvert = menuDuCadre(documentDuCadre($this->get($entree['url'])));
        expect(array_keys(entreesCourantes($ouvert)))->toBe([$libelle])
            ->and($ouvert['Plus']['courant'] !== null)->toBe(in_array($libelle, ['Profil et sécurité', 'Aide'], true));
    }
    $this->get($menu['Plus']['url'])->assertOk()->assertSee(route('mon-compte.profil'))->assertSee(route('aide.index'));
    $this->get(route('mon-compte.espaces'))->assertSeeText('Aucun accès actif')->assertDontSeeText('Administration')->assertDontSeeText('Espace relais');
});

test('un professeur et une famille retrouvent leurs espaces et leurs demandes', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $prof] = inscriptionFictive();
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->for($prof)->create();

    $this->actingAs($prof)->get(route('mon-compte.espaces'))->assertOk()
        ->assertSee(route('enseignement.cours', $cours))->assertSeeText('Professeur');
    // Devant sa classe, le professeur part de ses cours ; son compte reste à un geste.
    $menu = menuDuCadre(documentDuCadre($this->get(route('enseignement.cours', $cours))));
    // Il ne répond à aucune famille : pas d'entrée qui le sorte de l'école.
    expect(array_keys($menu))->toBe(['Mes cours', 'Mon compte'])->and($menu['Mes cours']['courant'])->toBe('true')
        ->and($menu['Mes cours']['url'])->toBe(route('enseignement.index'))->and($menu['Mon compte']['url'])->toBe(route('mon-compte'));
    expect(menuDuCadre(documentDuCadre($this->get(route('enseignement.index'))))['Mes cours']['courant'])->toBe('page');
    $this->get(route('mon-compte.demandes'))->assertOk()->assertSee(route('enseignement.index'))->assertSee(route('famille.demandes'));
    expect(menuDuCadre(documentDuCadre($this->get(route('famille.demandes'))))['Demandes']['courant'])->toBe('true');
});

test('un professeur chargé de répondre aux familles ouvre leurs questions dans l’espace de son école', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $prof] = inscriptionFictive();
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->for($prof)->create();
    // Une autre école, où il répond aussi, ne se mêle pas à ce cours.
    $ailleurs = SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create())->create(['user_id' => $prof->id]);
    $lire = fn (): array => menuDuCadre(documentDuCadre($this->actingAs($prof)->get(route('enseignement.cours', $cours))));
    expect(array_keys($lire()))->toBe(['Mes cours', 'Mon compte']);

    $mandat = SchoolMembership::factory()->gestionnaire($site)->create(['user_id' => $prof->id, 'can_answer_enquiries' => true]);
    $menu = $lire();
    expect(array_keys($menu))->toBe(['Mes cours', 'Questions', 'Mon compte'])
        ->and($menu['Questions']['url'])->toBe(AdressesEcole::questions($mandat))->not->toBe(AdressesEcole::questions($ailleurs));
    $this->get($menu['Questions']['url'])->assertOk()->assertDontSeeText('Mes messages aux écoles');
});

test('le menu ne coûte pas une requête par entrée', function () {
    $admin = agentInterne();
    $site = Campus::factory()->publiee()->create(['public_number' => 710207, 'public_slug' => 'compte-requetes']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create()->load('institution', 'campus', 'fonction');
    $compter = function (User $compte, string $url, string $nom, ?SchoolMembership $mandat): int {
        $requete = Request::create($url);
        $requete->setUserResolver(fn () => $compte);
        $requete->setRouteResolver(fn () => Route::getRoutes()->getByName($nom)->bind($requete));
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(Cadre::pour($requete, $mandat))->not->toBeNull();

        return count(DB::getQueryLog());
    };
    expect($compter($admin, route('admin'), 'admin', null))->toBeLessThanOrEqual(2)
        // La dernière : le nombre de conversations à lire, sur « Questions ».
        ->and($compter($mandat->user, route('ecole.page.espace', 710207), 'ecole.page.espace', $mandat))->toBeLessThanOrEqual(5)
        // Une seule : le nombre de conversations à lire, sur « Messages ».
        ->and($compter($mandat->user, route('mon-compte'), 'mon-compte', null))->toBe(1);
});

test('les pages de connexion et les pages publiques gardent leur en-tête', function () {
    foreach ([route('login'), route('register'), route('password.request'), route('accueil')] as $url) {
        $doc = documentDuCadre($this->get($url));
        expect($doc->querySelector('header.bandeau'))->not->toBeNull()->and($doc->querySelector('.menu-local'))->toBeNull();
    }
    $doc = documentDuCadre($this->actingAs(User::factory()->unverified()->create())->get(route('verification.notice')));
    expect($doc->querySelector('header.bandeau'))->not->toBeNull()->and($doc->querySelector('.menu-local'))->toBeNull();
});

test('toutes les pages des espaces sont à deux clics du menu, ou s’ouvrent depuis leur liste', function () {
    activerEssaiScolaire('professeur', 'archives', 'famille');
    ['site' => $site, 'direction' => $direction, 'inscription' => $annee, 'etudiant' => $eleve] = inscriptionFictive();
    TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($direction, 'mandat')->for($eleve)->create();

    $aDeuxClics = [];
    $nomDe = function (string $url): ?string {
        try {
            return Route::getRoutes()->match(Request::create($url))->getName();
        } catch (HttpException) {
            return null;
        }
    };
    $parcours = [
        [agentInterne(), route('admin')], [$direction->user, route('ecole.page.espace', $site->public_number)], [$eleve, route('mon-compte')],
    ];
    foreach ($parcours as [$personne, $depart]) {
        $this->actingAs($personne)->withSession(preuveDeSecondFacteur($personne));
        foreach (menuDuCadre(documentDuCadre($this->get($depart))) as $entree) {
            $aDeuxClics[] = $nomDe($entree['url']);
            $page = $this->get($entree['url']);
            foreach (documentDuCadre($page)->querySelectorAll('main a[href]') as $lien) {
                $aDeuxClics[] = $nomDe($lien->getAttribute('href'));
            }
        }
    }

    // Une page qui montre un seul objet s'ouvre depuis sa liste, elle-même à deux clics au plus.
    $depuisLaListe = [
        'admin.accords.site' => 'admin.accords', 'aide.acces.consulter' => 'aide.acces.index', 'aide.assistance.consulter' => 'aide.assistance.index',
        'admin.catalogue.site' => 'admin.catalogue.index', 'admin.catalogue.publier.voir' => 'admin.catalogue.index',
        'admin.formations.site' => 'admin.formations.index', 'admin.formations.completer' => 'admin.formations.index', 'admin.formations.preparer' => 'admin.formations.index',
        'admin.gouvernance.voir' => 'admin.gouvernance.index', 'admin.messages.detail' => 'admin.messages.index',
        'admin.rubriques.apercu' => 'admin.rubriques.index', 'admin.rubriques.ma-page' => 'admin.rubriques.index',
        'admin.rubriques.apercu-famille' => 'admin.rubriques.index', 'admin.rubriques.site' => 'admin.rubriques.index',
        'admin.catalogue.photo' => 'admin.catalogue.index', 'admin.catalogue.photo.cachee' => 'admin.catalogue.index', 'admin.signalements.examiner' => 'admin.signalements.index', 'admin.signalements.photo' => 'admin.signalements.index',
        'admin.relais.voir' => 'admin.relais', 'admin.utilisateurs.voir' => 'admin.utilisateurs.index', 'admin.relire' => 'admin.utilisateurs.index', 'admin.paie.index' => 'admin.relais',
        'dialogue.ecrire' => 'dialogue.index', 'dialogue.lire' => 'dialogue.index', 'acces.consequences' => 'acces.index',
        'mon-compte.adresse.confirmer' => 'mon-compte', 'ecole.choisir' => 'mon-compte', 'archives.document' => 'mon-compte.espaces', 'archives.voir' => 'mon-compte.espaces',
        'famille.enfant' => 'mon-compte.espaces', 'famille.avis' => 'mon-compte.espaces', 'scolarite.document' => 'mon-compte.espaces', 'promoteur.voir' => 'mon-compte.espaces', 'promoteur.relire' => 'mon-compte.espaces',
        'ecole.page.equipe.historique' => 'ecole.page.equipe.index', 'ecole.page.questions.lire' => 'ecole.page.questions.index',
        'ecole.page.lieux' => 'ecole.page.hub', 'ecole.page.invitations.plusieurs' => 'ecole.page.invitations.index', 'ecole.page.invitations.plusieurs.verification' => 'ecole.page.invitations.index', 'ecole.page.formations.preparer' => 'ecole.page.formations', 'ecole.page.rubrique.apercu' => 'ecole.page.hub', 'ecole.page.proposee.photo' => 'ecole.page.hub',
    ];
    // Les mêmes pages pour une école sans numéro public : elles suivent le même menu, vérifié plus bas.
    $sansNumero = ['ecole.espace', 'ecole.plus', 'aide.direction.index', 'equipe.index', 'equipe.historique', 'fonctions.index', 'ecole.dialogue.index', 'ecole.dialogue.lire',
        'accords.index', 'accords.confirmer', 'ecole.formations.site', 'ecole.formations.preparer', 'horaires.fiche', 'ecole.ma-page', 'ecole.ma-page.apercu',
        'ecole.ma-page.historique', 'ecole.ma-page.proposee.photo', 'ecole.rubriques.apercu', 'ecole.rubriques.site', 'ecole.invitations.index', 'ecole.invitations.plusieurs', 'ecole.invitations.plusieurs.verification'];

    $manquantes = [];
    foreach (Route::getRoutes()->getRoutesByMethod()['GET'] as $route) {
        $nom = (string) $route->getName();
        if (preg_match('~^(admin|mon-compte|mon-ecole)(/|$)~', $route->uri()) !== 1 || in_array($nom, ['dialogue.ecrire.ancien', 'ecole.page.ancien-ma-page', ...$sansNumero], true)) {
            continue;
        }
        $liste = $depuisLaListe[$nom] ?? $nom;
        if (! in_array($liste, $aDeuxClics, true)) {
            $manquantes[] = $nom;
        }
    }
    expect($manquantes)->toBe([]);
});

test('seule l’administration est tutoyée par les scripts de la page', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710211, 'public_slug' => 'rive']);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create()->user;
    $titre = SchoolOwnership::factory()->create(['institution_id' => $site->institution_id, 'user_id' => $directeur->id]);
    foreach ([route('ecole.page.hub', 710211), route('promoteur.voir', $titre), route('mon-compte')] as $adresse) {
        expect(documentDuCadre($this->actingAs($directeur)->get($adresse))->body->hasAttribute('data-tutoie'))->toBeFalse($adresse);
    }
    expect(documentDuCadre(ouvrirEnInterne(agentInterne(), route('admin.relais')))->body->hasAttribute('data-tutoie'))->toBeTrue();
});

test('un écran ouvert depuis un autre porte un seul chemin de retour, au-dessus de son titre', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710212, 'public_slug' => 'colline']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $ecrans = [
        [$mandat->user, route('ecole.page.rubrique', [710212, 'equipements']), 'Page publique'], [$mandat->user, route('ecole.page.formations', 710212), 'Page publique'],
        [$mandat->user, route('ecole.page.historique', 710212), 'Page publique'], [$mandat->user, route('ecole.page.accords.index', [710212, 'rubrique' => 'telephone']), 'Page publique'],
        [$mandat->user, route('horaires.fiche', [$mandat, $site]), 'Mon espace école'],
    ];
    foreach (['admin.relais', 'admin.accords', 'admin.roles', 'admin.messages.index', 'admin.publication.index'] as $nom) {
        $ecrans[] = [null, route($nom), 'À traiter'];
    }
    $ecrans[] = [null, route('admin.accords.site', [$site, 'telephone']), 'Accords de publication'];
    foreach ($ecrans as [$compte, $adresse, $libelle]) {
        $page = documentDuCadre($compte ? $this->actingAs($compte)->get($adresse) : ouvrirEnInterne(agentInterne(), $adresse));
        $retours = $page->querySelectorAll('main .retour-a-traiter a');
        expect($retours->length)->toBe(1, $adresse)->and(trim($retours[0]->textContent))->toBe($libelle)
            ->and($retours[0]->compareDocumentPosition($page->querySelector('main h1')) & Node::DOCUMENT_POSITION_FOLLOWING)->toBeGreaterThan(0, $adresse)
            // Un point ne sépare plus deux liens : au téléphone, il ouvrait la ligne suivante.
            ->and($page->querySelector('main')->textContent)->not->toContain('←')->not->toMatch('/\n\s*·\s*\n/u');
    }
});

test('une école sans numéro public garde un menu dont chaque entrée s’ouvre', function () {
    $site = Campus::factory()->brouillon()->create();
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();
    $menu = menuDuCadre(documentDuCadre($this->actingAs($directeur->user)->get(route('ecole.espace', $directeur))));
    expect(array_keys($menu))->toBe(['Accueil', 'Horaires', 'Questions', 'Équipe', 'Plus']);
    foreach ($menu as $entree) {
        $page = documentDuCadre($this->get($entree['url']));
        expect(array_keys(menuDuCadre($page)))->toBe(array_keys($menu));
        foreach (placesDuCadre($page) as $url) {
            if (str_contains($url, '/mon-ecole/')) {
                $this->get($url)->assertOk();
            }
        }
    }
});
