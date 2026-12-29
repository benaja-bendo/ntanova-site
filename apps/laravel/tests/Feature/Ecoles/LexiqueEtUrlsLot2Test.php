<?php

use App\Actions\Identite\ConnexionNavigateur;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

test('public : /ecoles/{numero}/poser-une-question redirige vers la connexion puis revient avec le contexte et garde la compatibilité', function () {
    $site = Campus::factory()->publiee()->create([
        'public_number' => 710001,
        'public_slug' => 'lycee-test',
        'label' => 'Site Centre',
    ]);
    $site->cycles()->create(['cycle' => 'autre_formation']);
    $programme = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation',
        'title' => 'Informatique bureautique',
        'public_code' => 'info-bureautique',
    ]);
    SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    // La page publique affiche le vocabulaire unifié et le nouveau lien
    $this->get($site->adressePublique().'/?formation=info-bureautique')
        ->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertSeeText('Poser une question à l’école')
        ->assertDontSeeText('Écrire à la direction')
        ->assertSee('Partager la page')
        ->assertDontSee('Partager la fiche')
        ->assertSee('/ecoles/710001/poser-une-question?formation=info-bureautique&amp;sujet=formation', false);

    // L'ancienne URL /mon-compte/messages/ecrire/{numero} redirige en conservant le contexte
    $this->get('/mon-compte/messages/ecrire/710001?formation='.$programme->id.'&sujet=formation')
        ->assertRedirect(route('dialogue.ecrire', ['numero' => '710001', 'formation' => $programme->id, 'sujet' => 'formation']));

    // Sans connexion : redirige vers /login puis revient après connexion avec ?formation=&sujet=
    $urlCible = route('dialogue.ecrire', ['numero' => '710001', 'formation' => $programme->id, 'sujet' => 'formation']);
    $this->get($urlCible)->assertRedirect(route('login'));

    $this->post('/login', [
        'email' => $visiteur->email,
        'password' => 'password',
    ])->assertRedirect($urlCible);

    $this->get($urlCible)
        ->assertOk()
        ->assertSeeText('Poser une question à l’école')
        ->assertSeeText('Informatique bureautique')
        ->assertSee('value="formation" selected', false);
});

test('mono-hôte : URL lisibles en tirets, lexique unifié, résolution du mandat actif et redirection des anciennes URL UUID', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create([
        'public_number' => 710002,
        'public_slug' => 'groupe-scolaire-alpha',
        'label' => 'Campus Principal',
    ]);
    $site->cycles()->create(['cycle' => 'primaire']);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $tiers = User::factory()->create();

    // Un tiers ne peut accéder ni aux nouvelles ni aux anciennes URL
    $this->actingAs($tiers);
    $this->get('/mon-ecole/710002/page-publique')->assertNotFound()->assertDontSee($site->institution->name);
    $this->get('/mon-ecole/710002/ma-page')->assertNotFound()->assertDontSee($site->institution->name);
    $this->get('/mon-ecole/710002/page-publique/mot-de-la-direction')->assertNotFound()->assertDontSee($site->institution->name);
    $this->get(route('ecole.rubriques.site', [$direction, $site, 'mot_direction']))->assertNotFound()->assertDontSee($site->institution->name);

    // Accès direction : URL lisibles et vocabulaire unifié sans jargon BDD
    $this->actingAs($direction->user);
    $this->get('/mon-ecole/710002')
        ->assertOk()
        ->assertSeeText('Page publique')
        ->assertSeeTextInOrder(['Accueil', 'Page publique', 'Questions', 'Équipe', 'Plus'])
        ->assertDontSeeText('Confirmer la fiche')
        ->assertDontSeeText('Questions des visiteurs')
        ->assertDontSeeText('Mandats actifs')
        ->assertSee('/mon-ecole/710002/page-publique', false)
        ->assertSee('/mon-ecole/710002/questions', false)
        ->assertSee('/mon-ecole/710002/equipe', false);

    $hub = $this->get('/mon-ecole/710002/page-publique')
        ->assertOk()
        ->assertSeeText('Confirmer la page')
        ->assertDontSeeText('Confirmer la fiche');

    foreach (CampusSectionProposal::SLUGS as $cle => $slug) {
        $hub->assertSee('/mon-ecole/710002/page-publique/'.$slug, false);
        $this->get('/mon-ecole/710002/page-publique/'.$slug)
            ->assertOk()
            ->assertSeeText('Vos demandes')
            ->assertDontSeeText('Suivi des propositions')
            ->assertDontSeeText('fiche publique');
    }

    // Dépôt direct via l'URL lisible en tirets
    $this->post('/mon-ecole/710002/page-publique/mot-de-la-direction/enregistrer', [
        'statement_body' => 'Bienvenue pour la rentrée.',
        'statement_stated_on' => ContenuRubrique::jour(),
    ])->assertRedirect(url('/mon-ecole/710002/page-publique/mot-de-la-direction'));

    $this->get('/mon-ecole/710002/page-publique')
        ->assertOk()
        ->assertSeeText('Vos demandes (1)')
        ->assertSeeText('1 changement attend NTanova')
        ->assertSeeText('Envoyée à NTanova');

    // Ancien slug en underscore sur la nouvelle URL -> 301 vers le slug en tirets
    $this->get('/mon-ecole/710002/page-publique/mot_direction')
        ->assertMovedPermanently()
        ->assertRedirect(url('/mon-ecole/710002/page-publique/mot-de-la-direction'));

    // Anciennes URL UUID -> redirections propres vers les nouvelles URL lisibles
    $this->get(route('ecole.ma-page', [$direction, $site]))
        ->assertRedirect(url('/mon-ecole/710002/page-publique'));
    $this->get(route('ecole.ma-page.apercu', [$direction, $site]))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/apercu'));
    $this->get(route('ecole.rubriques.site', [$direction, $site, 'places_effectifs']))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/places-et-effectifs'));
    $this->get(route('ecole.rubriques.site', [$direction, $site, 'enseignement']))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/cycles-langues-horaires'));
    $this->get(route('ecole.rubriques.site', [$direction, $site, 'agrements']))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/references-administratives'));
    $this->get(route('ecole.formations.site', [$direction, $site]))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/formations'));
    $this->get(route('accords.confirmer', [$direction, $site]))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/confirmer'));
    $this->get(route('accords.index', [$direction, $site, 'telephone']))
        ->assertRedirect(url('/mon-ecole/710002/page-publique/accords/telephone'));

    // Double mandat sur le même site : isolation conservée via ?mandat=
    $gestionnaire = SchoolMembership::factory()->gestionnaire($site)->for($direction->user)->create();
    $this->get('/mon-ecole/710002/page-publique?mandat='.$gestionnaire->id)
        ->assertOk()
        ->assertDontSeeText('Confirmer la page');
    $this->post('/mon-ecole/710002/page-publique/identite-et-liens/enregistrer?mandat='.$gestionnaire->id, [
        'label' => 'Site Modifié',
        'name' => 'Tentative Nom Commun',
    ])->assertForbidden();
    // Multi-sites + direction d'établissement (campus_id nul) :
    // 1. Le tableau de bord trie par public_number (710001 avant 710002),
    // 2. Tous les liens (questions, equipe, fonctions, invitations, difficultes, retour espace) utilisent /mon-ecole/710001/...,
    // 3. Toutes les anciennes URL /mon-ecole/mandats/<uuid>/... redirigent en 302 (aucun doublon 200).
    $siteCentre = Campus::factory()->publiee()->create([
        'public_number' => 710011,
        'public_slug' => 'flamboyants-centre',
        'label' => 'Campus Centre',
    ]);
    $siteAnnexe = Campus::factory()->for($siteCentre->institution)->publiee()->create([
        'public_number' => 710012,
        'public_slug' => 'flamboyants-annexe',
        'label' => 'Annexe Ngoyo',
    ]);
    $directeurGeneral = SchoolMembership::factory()->directeurEtablissement($siteCentre->institution)->create();
    $this->actingAs($directeurGeneral->user);

    $this->get('/mon-ecole/710011')
        ->assertOk()
        ->assertSeeInOrder(['Campus Centre', 'Annexe Ngoyo'])
        ->assertSee('/mon-ecole/710011/questions', false)
        ->assertSee('/mon-ecole/710011/equipe', false)
        ->assertDontSee('/mon-ecole/mandats/', false);
    // Ce que l'accueil ne répète plus reste dans « Plus ».
    $this->get('/mon-ecole/710011/plus')->assertOk()
        ->assertSee('/mon-ecole/710011/fonctions', false)
        ->assertSee('/mon-ecole/710011/invitations', false)
        ->assertSee('/mon-ecole/710011/difficultes', false)
        ->assertDontSee('/mon-ecole/mandats/', false);

    $this->get('/mon-ecole/710011/page-publique')
        ->assertOk()
        ->assertSee('href="'.url('/mon-ecole/710011').'"', false)
        ->assertDontSee('/mon-ecole/mandats/', false);

    foreach ([
        route('ecole.espace', $directeurGeneral) => url('/mon-ecole/710011'),
        route('ecole.dialogue.index', $directeurGeneral) => url('/mon-ecole/710011/questions'),
        route('equipe.index', $directeurGeneral) => url('/mon-ecole/710011/equipe'),
        route('fonctions.index', $directeurGeneral) => url('/mon-ecole/710011/fonctions'),
        route('ecole.invitations.index', ['mandat' => $directeurGeneral->id]) => url('/mon-ecole/710011/invitations'),
        route('aide.direction.index', $directeurGeneral) => url('/mon-ecole/710011/difficultes'),
    ] as $ancien => $cible) {
        $this->get($ancien)->assertRedirect($cible);
    }

    // Les liens de classes et formations sur la page publique sont relatifs (ne figent jamais l'hôte APP_URL)
    config(['app.url' => 'http://192.168.0.78:18095']);
    $siteCentre->cycles()->create(['cycle' => 'primaire']);
    CampusProgram::factory()->for($siteCentre)->create([
        'cycle' => 'primaire',
        'title' => 'Anglais professionnel du soir',
        'public_code' => 'anglais-soir',
    ]);
    $this->get('/ecoles/flamboyants-centre-710011/')
        ->assertOk()
        ->assertSee('href="/ecoles/flamboyants-centre-710011/?classe=primaire"', false)
        ->assertSee('href="/ecoles/flamboyants-centre-710011/?formation=anglais-soir"', false)
        ->assertDontSee('href="http://192.168.0.78:18095/ecoles/flamboyants-centre-710011/?', false);

    // Badges visiteur (/mon-compte) et école (/mon-ecole/{numero}) selon le dernier intervenant du fil
    $visiteur = User::factory()->create();
    $echange = SchoolEnquiry::factory()->pourSite($siteCentre)->create([
        'user_id' => $visiteur->id,
    ]);
    // 1. Question initiale sans réponse : 0 côté visiteur, 1 à traiter côté école
    $this->actingAs($visiteur)->get('/mon-compte')->assertOk()->assertDontSeeText('1 réponse');
    $this->actingAs($directeurGeneral->user)->get('/mon-ecole/710011')->assertOk()->assertSeeText('Une question attend votre réponse');

    // 2. Première réponse de l'école : 1 réponse côté visiteur, 0 à traiter côté école
    $this->actingAs($directeurGeneral->user)
        ->post('/mon-ecole/710011/questions/'.$echange->id.'/repondre', ['reponse' => 'Réponse de la direction.'])
        ->assertRedirect();
    $this->actingAs($visiteur)->get('/mon-compte')->assertOk()->assertSeeText('1 réponse');
    $this->actingAs($directeurGeneral->user)->get('/mon-ecole/710011')->assertOk()->assertSeeText('Rien n’attend votre réponse');

    // 3. Précision du visiteur : le badge disparaît côté visiteur et revient à « une question attend » côté école
    $this->actingAs($visiteur)
        ->post(route('dialogue.suivre', $echange), ['precision' => 'Pouvez-vous préciser les horaires ?'])
        ->assertRedirect();
    $this->actingAs($visiteur)->get('/mon-compte')->assertOk()->assertDontSeeText('1 réponse');
    $this->actingAs($directeurGeneral->user)->get('/mon-ecole/710011')->assertOk()->assertSeeText('Une question attend votre réponse');

    // 4. Complément de réponse de l'école : « 1 réponse » revient côté visiteur, 0 côté école
    $this->actingAs($directeurGeneral->user)
        ->post('/mon-ecole/710011/questions/'.$echange->id.'/repondre', ['reponse' => 'De 18 h à 20 h.'])
        ->assertRedirect();
    $this->actingAs($visiteur)->get('/mon-compte')->assertOk()->assertSeeText('1 réponse');
    $this->actingAs($directeurGeneral->user)->get('/mon-ecole/710011')->assertOk()->assertSeeText('Rien n’attend votre réponse');

    // 5. Échange clos : aucun badge des deux côtés
    $this->actingAs($visiteur)->post(route('dialogue.clore', $echange))->assertRedirect();
    $this->actingAs($visiteur)->get('/mon-compte')->assertOk()->assertDontSeeText('1 réponse');
    $this->actingAs($directeurGeneral->user)->get('/mon-ecole/710011')->assertOk()->assertSeeText('Rien n’attend votre réponse');
});

test('multi-hôtes (ecole.ntanova.test) : chemins /{numero}/ma-page/{slug}, isolation d’hôte et compatibilité UUID', function () {
    $routesInitiales = app('router')->getRoutes();
    $configInitiale = [
        'app.url' => config('app.url'),
        'espaces.hotes' => config('espaces.hotes'),
    ];

    try {
        config([
            'app.url' => 'https://ntanova.test',
            'espaces.hotes' => [
                'site' => 'ntanova.test',
                'ecole' => 'ecole.ntanova.test',
                'relais' => 'relais.ntanova.test',
            ],
        ]);
        URL::forceScheme('https');
        URL::forceRootUrl('https://ntanova.test');
        app('url')->setRequest(Request::create('https://ecole.ntanova.test/'));

        // Recharge les routes comme au démarrage avec ESPACES_ECOLE=ecole.ntanova.test
        $collection = new RouteCollection;
        app('router')->setRoutes($collection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::middleware('web')->domain('ntanova.test')->get('/login', fn () => 'login')->name('login');
        Route::middleware('web')->domain('ntanova.test')->post('/logout', fn () => 'logout')->name('logout');
        $collection->refreshNameLookups();
        $collection->refreshActionLookups();

        $site = Campus::factory()->publiee()->create([
            'public_number' => 710003,
            'public_slug' => 'ecole-sous-domaine',
            'label' => 'Site Sud',
        ]);
        $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
        $connexion = app(ConnexionNavigateur::class)->ouvrir($direction->user);

        expect(AdressesEcole::prefixe())->toBe('')
            ->and(AdressesEcole::maPage($site, $direction))->toBe('https://ecole.ntanova.test/710003/page-publique')
            ->and(AdressesEcole::rubrique($site, 'mot_direction', $direction))->toBe('https://ecole.ntanova.test/710003/page-publique/mot-de-la-direction')
            ->and(AdressesEcole::rubrique($site, 'places_effectifs', $direction))->toBe('https://ecole.ntanova.test/710003/page-publique/places-et-effectifs')
            ->and(AdressesEcole::rubrique($site, 'enseignement', $direction))->toBe('https://ecole.ntanova.test/710003/page-publique/cycles-langues-horaires')
            ->and(AdressesEcole::rubrique($site, 'agrements', $direction))->toBe('https://ecole.ntanova.test/710003/page-publique/references-administratives');

        // Sur ecole.ntanova.test : toutes les URL lisibles sans /mon-ecole fonctionnent
        $sessionEcole = ['connexion.id' => $connexion, 'connexion.hote' => 'ecole.ntanova.test'];
        $this->actingAs($direction->user)->withSession($sessionEcole);

        $this->get('https://ecole.ntanova.test/710003/page-publique')
            ->assertOk()
            ->assertSee('https://ecole.ntanova.test/710003/page-publique/mot-de-la-direction', false)
            ->assertDontSee('/mon-ecole/710003/', false);

        foreach (['mot-de-la-direction', 'places-et-effectifs', 'cycles-langues-horaires', 'references-administratives'] as $slug) {
            $this->get('https://ecole.ntanova.test/710003/page-publique/'.$slug)->assertOk();
        }
        // Les photos publiées viennent du site public : l'espace école autorise son adresse exacte, et aucune autre.
        CampusMedia::factory()->for($site)->create(['public_code' => 'cour']);
        foreach (['photos-et-logo', 'apercu'] as $page) {
            $reponse = $this->get('https://ecole.ntanova.test/710003/page-publique/'.$page)->assertOk()
                ->assertSee('src="https://ntanova.test/medias/710003/cour/apercu.webp"', false);
            expect($reponse->headers->get('Content-Security-Policy'))->toContain("; img-src 'self' https://ntanova.test data: blob:;")
                ->toContain("; form-action 'self' https://ntanova.test https://relais.ntanova.test;");
        }
        $this->get('https://ecole.ntanova.test/710003/questions')->assertOk()->assertSeeText('Questions reçues');
        $this->get('https://ecole.ntanova.test/710003/equipe')->assertOk()->assertSeeText('Mon équipe');

        // Compatibilité des anciennes URL UUID sur ecole.ntanova.test
        $this->get('https://ecole.ntanova.test/mon-ecole/mandats/'.$direction->id.'/sites/'.$site->id.'/rubriques/mot_direction')
            ->assertRedirect('https://ecole.ntanova.test/710003/page-publique/mot-de-la-direction');

        // Sur le site public ntanova.test : /{numero}/page-publique n'existe pas (404), mais /ecoles/{numero}/poser-une-question existe
        $sessionSite = ['connexion.id' => $connexion, 'connexion.hote' => 'ntanova.test'];
        $this->actingAs($direction->user)->withSession($sessionSite);
        $this->get('https://ntanova.test/710003/page-publique')->assertNotFound();

        $visiteur = User::factory()->create();
        $connexionVisiteur = app(ConnexionNavigateur::class)->ouvrir($visiteur);
        $this->actingAs($visiteur)->withSession(['connexion.id' => $connexionVisiteur, 'connexion.hote' => 'ntanova.test']);
        $question = $this->get('https://ntanova.test/ecoles/710003/poser-une-question')
            ->assertOk()
            ->assertSeeText('Poser une question à l’école');
        expect($question->headers->get('Content-Security-Policy'))->toContain("; img-src 'self' data: blob:;");
    } finally {
        URL::forceScheme(null);
        URL::forceRootUrl(null);
        config($configInitiale);
        app('router')->setRoutes($routesInitiales);
        $routesInitiales->refreshNameLookups();
        $routesInitiales->refreshActionLookups();
    }
});
