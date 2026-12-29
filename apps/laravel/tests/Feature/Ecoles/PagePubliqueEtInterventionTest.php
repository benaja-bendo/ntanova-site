<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\ModePublication;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\AdminIntervention;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->jour = ContenuRubrique::jour();
});

test('Page publique remplace Ma page dans les URL et les menus, avec redirection 301 depuis /ma-page', function () {
    $site = Campus::factory()->publiee()->create([
        'public_slug' => 'lycee-savorgnan',
        'public_number' => 640001,
        'city' => 'Brazzaville',
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'lycee']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    $this->actingAs($mandat->user);

    $urlHub = route('ecole.page.hub', $site->public_number);
    expect($urlHub)->toContain('/page-publique');

    // L'ancienne URL /ma-page redirige en 301 vers /page-publique
    $this->get('/mon-ecole/640001/ma-page')
        ->assertRedirect('/mon-ecole/640001/page-publique')
        ->assertStatus(301);

    $this->get('/mon-ecole/640001/ma-page/identite')
        ->assertRedirect('/mon-ecole/640001/page-publique/identite')
        ->assertStatus(301);

    // L'écran Page publique affiche les nouveaux titres et la barre de complétude
    $this->get($urlHub)
        ->assertOk()
        ->assertSeeText('Gestion de la page publique')
        ->assertSeeText('Voir la page en ligne')
        ->assertSeeText('Mise à jour directe')
        ->assertSeeText('Complétude de la page publique');

    // L'accueil école affiche bien Page publique / Gérer la page publique
    $this->get(route('ecole.page.espace', $site->public_number))
        ->assertOk()
        ->assertSeeText('Page publique')
        ->assertSeeText('Gérer la page publique')
        ->assertSeeText('Voir la page en ligne');
});

test('créer une école au catalogue ou depuis un signalement la publie immédiatement avec un numéro public', function () {
    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));

    $this->post(route('admin.catalogue.creer'), [
        'nom' => 'Collège Moderne de Bacongo',
        'type' => 'privee',
        'ville' => 'Brazzaville',
        'quartier' => 'Bacongo',
    ])->assertRedirect();

    $site = Campus::query()->whereHas('institution', fn ($q) => $q->where('name', 'Collège Moderne de Bacongo'))->firstOrFail();
    expect($site->publication)->toBe(Publication::Publiee)
        ->and($site->public_number)->not->toBeNull()
        ->and($site->public_slug)->not->toBeNull()
        ->and($site->publication_mode)->toBe(ModePublication::Direct);

    // La fiche est immédiatement accessible publiquement même si des informations restent à compléter
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertSeeText('Collège Moderne de Bacongo');

    // Un signalement accepté en nouvelle école est aussi immédiatement en ligne
    $relais = User::factory()->create();
    $signalement = SchoolReport::factory()->create([
        'author_id' => $relais->id,
        'school_name' => 'École Primaire de Mfilou',
        'city' => 'Brazzaville',
        'status' => 'soumis',
    ]);

    $this->post(route('admin.signalements.decider', $signalement), [
        'geste' => 'creer',
        'revision' => 1,
        'message' => 'École vérifiée et créée.',
        'nom' => 'École Primaire de Mfilou',
        'type' => 'privee',
        'ville' => 'Brazzaville',
        'compare' => '1',
    ])->assertRedirect();

    $siteRelais = $signalement->refresh()->campus;
    expect($siteRelais)->not->toBeNull()
        ->and($siteRelais->publication)->toBe(Publication::Publiee)
        ->and($siteRelais->public_number)->not->toBeNull();
});

test('en mode direct par défaut, un responsable publie immédiatement rubriques, horaires, téléphone et formations sans validation manuelle', function () {
    $site = Campus::factory()->publiee()->create([
        'public_slug' => 'groupe-autonomie',
        'public_number' => 640002,
        'city' => 'Pointe-Noire',
        'publication_mode' => ModePublication::Direct,
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    $this->actingAs($mandat->user);

    // 1. Identité (ex. correction de faute typographique) publiée immédiatement
    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'identite']), [
        'name' => 'Groupe Scolaire Autonomie Corrigé',
        'label' => 'Campus Tié-Tié',
        'retour_hub' => '1',
    ])->assertRedirect(route('ecole.page.hub', $site->public_number));

    expect($site->refresh()->label)->toBe('Campus Tié-Tié')
        ->and($site->institution->refresh()->name)->toBe('Groupe Scolaire Autonomie Corrigé');

    $trace = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'identite')->sole();
    expect($trace->direct_publication)->toBeTrue()
        ->and($trace->status)->toBe('constatee')
        ->and($trace->published_at)->not->toBeNull();

    // 2. Enseignement + Horaires unifiés publiés immédiatement
    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'enseignement']), [
        'cycles' => ['primaire', 'college'],
        'teaching_languages' => ['fr', 'en'],
        'shifts' => ['matin', 'apres_midi'],
        'curriculum_note' => 'Programme officiel renforcé',
        'declared_on' => $this->jour,
    ])->assertRedirect();

    expect($site->refresh()->shifts)->toBe(['matin', 'apres_midi'])
        ->and($site->cycles()->actifs()->pluck('cycle')->sort()->values()->all())->toBe(['college', 'primaire']);

    // 3. Téléphone publié immédiatement
    $preuve = app(AccordDePublication::class)->preuve($site, $mandat, RubriquePublique::Telephone);
    $this->post(route('ecole.page.accords.donner', [$site->public_number, 'telephone']), [
        'numero' => '06 555 44 33',
        'accord' => '1',
        'preuve' => $preuve,
        'retour_hub' => '1',
    ])->assertRedirect(route('ecole.page.hub', $site->public_number));

    $accord = PublicationAgreement::query()->where('campus_id', $site->id)->sole();
    expect($accord->direct_publication)->toBeTrue()
        ->and($accord->status)->toBe('constate')
        ->and($accord->published_at)->not->toBeNull();

    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertSeeText('Groupe Scolaire Autonomie Corrigé')
        ->assertSeeText('06 555 44 33');

    // 4. Formation publiée immédiatement
    $pageForm = $this->get(route('ecole.page.formations.preparer', [$site->public_number, 'creer']))->assertOk();
    preg_match('/name="preuve" value="([^"]+)"/', $pageForm->getContent(), $mInit);
    expect($mInit[1] ?? null)->not->toBeEmpty();

    $resApercu = $this->post(route('ecole.page.formations.preparer', [$site->public_number, 'creer']), [
        'geste' => 'apercu',
        'preuve' => $mInit[1],
        'cycle' => 'college',
        'titre' => 'Collège Général',
        'date' => $this->jour,
    ])->assertOk();

    preg_match('/name="preuve" value="([^"]+)"/', $resApercu->getContent(), $m);
    expect($m[1] ?? null)->not->toBeEmpty();

    $this->post(route('ecole.page.formations.preparer', [$site->public_number, 'creer']), [
        'geste' => 'envoyer',
        'preuve' => $m[1],
        'accord' => '1',
    ])->assertRedirect();

    expect($site->programs()->actifs()->where('title', 'Collège Général')->exists())->toBeTrue();
    expect(ProgramProposal::query()->where('campus_id', $site->id)->sole()->direct_publication)->toBeTrue();
});

test('l’administration pilote les droits haut niveau (mode relecture et désactivation d’options) sans éditer les rubriques directement', function () {
    $site = Campus::factory()->publiee()->create([
        'public_slug' => 'ecole-pilotee',
        'public_number' => 640003,
        'city' => 'Pointe-Noire',
        'publication_mode' => ModePublication::Direct,
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $decideur = agentInterne('decideur');

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));

    // Le dossier admin affiche le panneau Droits & options et la synthèse lecture seule (sans lien direct vers les éditeurs de rubriques)
    $this->get(route('admin.catalogue.site', $site))
        ->assertOk()
        ->assertSeeText('Droits & options de la page publique')
        ->assertSeeText('Intervenir en support')
        ->assertDontSee(route('admin.rubriques.site', [$site, 'identite']), false);

    // L'admin bascule cette école en mode relecture et désactive la rubrique « actualites » et « mot_direction »
    $options = array_fill_keys(array_keys(Campus::OPTIONS_PAGE), '1');
    unset($options['actualites'], $options['mot_direction']);

    $this->post(route('admin.catalogue.options', $site), [
        'publication_mode' => ModePublication::Relecture->value,
        'options' => $options,
    ])->assertRedirect();

    $site->refresh();
    expect($site->publication_mode)->toBe(ModePublication::Relecture)
        ->and($site->optionActive('actualites'))->toBeFalse()
        ->and($site->optionActive('mot_direction'))->toBeFalse()
        ->and($site->optionActive('identite'))->toBeTrue();

    // Côté école : la rubrique désactivée est refusée et une rubrique active repasse par la file de relecture
    $this->actingAs($mandat->user);
    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'mot_direction']), [
        'statement_body' => 'Tentative sur option désactivée',
        'statement_stated_on' => $this->jour,
    ])->assertRedirect()->assertSessionHasErrors('rubrique');

    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'identite']), [
        'label' => 'Nom en attente de relecture',
    ])->assertRedirect();

    expect($site->refresh()->label)->not->toBe('Nom en attente de relecture');
    $prop = CampusSectionProposal::query()->where('campus_id', $site->id)->sole();
    expect($prop->status)->toBe('envoyee')->and($prop->direct_publication)->toBeFalse();
});

test('session d’intervention admin : deux textes distincts (sans garant vs avec garant), accès complet à l’espace école, zéro faux mandat, et sortie propre', function () {
    $decideur = agentInterne('decideur');
    $intrus = User::factory()->create();

    // A. École SANS garant officiel -> mode « gestion »
    $siteSansGarant = Campus::factory()->publiee()->create([
        'public_slug' => 'ecole-sans-garant',
        'public_number' => 640004,
        'city' => 'Dolisie',
        'publication_mode' => ModePublication::Relecture,
        'page_options' => ['mot_direction' => false],
    ]);
    CampusCycle::factory()->for($siteSansGarant)->create(['cycle' => 'primaire']);

    // Un utilisateur non admin ne peut jamais ouvrir d'intervention
    $this->actingAs($intrus)
        ->post(route('admin.catalogue.intervenir', $siteSansGarant))
        ->assertForbidden();

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));

    // Le dossier affiche « Gérer l'espace école » (sans garant)
    $this->get(route('admin.catalogue.site', $siteSansGarant))
        ->assertOk()
        ->assertSeeText('Gérer l’espace école');

    $this->post(route('admin.catalogue.intervenir', $siteSansGarant), [
        'destination' => 'espace',
    ])->assertRedirect(route('ecole.page.espace', $siteSansGarant->public_number));

    $interventionGestion = AdminIntervention::query()->where('campus_id', $siteSansGarant->id)->sole();
    expect($interventionGestion->mode)->toBe(AdminIntervention::MODE_GESTION)
        ->and($interventionGestion->admin_user_id)->toBe($decideur->id)
        ->and(SchoolMembership::query()->where('user_id', $decideur->id)->exists())->toBeFalse();

    // Accès complet à l'espace école avec le bandeau « Intervention NTanova » (sans garant officiel)
    $this->get(route('ecole.page.espace', $siteSansGarant->public_number))
        ->assertOk()
        ->assertSeeText('Intervention NTanova')
        ->assertSeeText('Aucun responsable officiel');

    // Accès aux onglets Équipe, Fonctions, Page publique
    $this->get(route('ecole.page.equipe.index', $siteSansGarant->public_number))->assertOk();
    $this->get(route('ecole.page.fonctions.index', $siteSansGarant->public_number))->assertOk();
    $this->get(route('ecole.page.hub', $siteSansGarant->public_number))
        ->assertOk()
        ->assertSeeText('Intervention NTanova');

    // Même si l'école est en mode relecture et que « mot_direction » est désactivé pour l'école, l'admin en intervention publie tout directement
    $this->post(route('ecole.page.rubrique.enregistrer', [$siteSansGarant->public_number, 'mot_direction']), [
        'statement_body' => 'Présentation complétée par NTanova.',
        'statement_stated_on' => $this->jour,
        'retour_hub' => '1',
    ])->assertRedirect(route('ecole.page.hub', $siteSansGarant->public_number));

    expect($siteSansGarant->refresh()->statement_body)->toBe('Présentation complétée par NTanova.');

    // Quitter l'intervention ramène au dossier admin et ferme la session
    $this->post(route('ecole.intervention.quitter'))
        ->assertRedirect(route('admin.catalogue.site', $siteSansGarant));

    expect($interventionGestion->refresh()->ended_at)->not->toBeNull()
        ->and(session()->has(InterventionAdmin::CLE_SESSION))->toBeFalse();

    // Une fois quittée, l'admin n'a plus accès à l'espace école
    $this->get(route('ecole.page.hub', $siteSansGarant->public_number))->assertNotFound();

    // B. École AVEC garant officiel -> mode « support »
    $siteAvecGarant = Campus::factory()->publiee()->create([
        'public_slug' => 'ecole-avec-garant',
        'public_number' => 640005,
        'city' => 'Brazzaville',
    ]);
    SchoolMembership::factory()->directeurDuSite($siteAvecGarant)->create();

    $this->post(route('admin.catalogue.intervenir', $siteAvecGarant), [
        'destination' => 'page',
        'motif' => 'Correction téléphone demandée par le directeur',
    ])->assertRedirect(route('ecole.page.hub', $siteAvecGarant->public_number));

    $interventionSupport = AdminIntervention::query()->where('campus_id', $siteAvecGarant->id)->sole();
    expect($interventionSupport->mode)->toBe(AdminIntervention::MODE_SUPPORT)
        ->and($interventionSupport->reason)->toBe('Correction téléphone demandée par le directeur');

    // Le bandeau affiche clairement le texte Support distinct + le motif
    $this->get(route('ecole.page.hub', $siteAvecGarant->public_number))
        ->assertOk()
        ->assertSeeText('Mode support NTanova')
        ->assertSeeText('direction officielle')
        ->assertSeeText('Correction téléphone demandée par le directeur');

    // Le journal des interventions apparaît dans le dossier admin
    $this->post(route('ecole.intervention.quitter'))->assertRedirect();
    $this->get(route('admin.catalogue.site', $siteAvecGarant))
        ->assertOk()
        ->assertSeeText('Interventions NTanova récentes')
        ->assertSeeText('Correction téléphone demandée par le directeur');
});

test('ajout de couverture, logo et photo de galerie fonctionne en publication directe et en session d’intervention admin', function () {
    Storage::fake('local');
    $site = Campus::factory()->publiee()->create([
        'public_slug' => 'ecole-photos-direct',
        'public_number' => 640006,
        'city' => 'Pointe-Noire',
        'publication_mode' => ModePublication::Direct,
    ]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    // École en mode direct : upload galerie puis logo immédiatement en ligne
    $this->actingAs($mandat->user);
    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'photos-et-logo']), [
        'kind' => 'gallery',
        'subject' => 'cour',
        'caption' => 'Cour de récréation',
        'controle_personnes' => '1',
        'fichier' => creerImageTest('cour.png', 800, 600),
        'retour_hub' => '1',
    ])->assertRedirect(route('ecole.page.hub', $site->public_number));

    expect($site->media()->actifs()->where('kind', 'gallery')->count())->toBe(1);

    // Admin en session d'intervention : upload couverture sans champs droit/source obligatoires
    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->post(route('admin.catalogue.intervenir', $site), ['destination' => 'page'])->assertRedirect();

    $this->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'photos-et-logo']), [
        'kind' => 'cover',
        'subject' => 'batiment',
        'caption' => 'Façade principale',
        'controle_personnes' => '1',
        'fichier' => creerImageTest('facade.png', 1000, 600),
        'retour_hub' => '1',
    ])->assertRedirect(route('ecole.page.hub', $site->public_number));

    expect($site->media()->actifs()->where('kind', 'cover')->count())->toBe(1);
});

test('session d’intervention en mode trois hôtes : liée à connexion.id sur l’hôte école, isolée par navigateur et révoquée à la sortie ou déconnexion', function () {
    $site = Campus::factory()->publiee()->create([
        'public_slug' => 'ecole-trois-hotes',
        'public_number' => 640007,
        'city' => 'Pointe-Noire',
    ]);
    $decideur = agentInterne('decideur');

    config()->set('espaces.hotes', [
        'site' => 'preprod.example.test',
        'ecole' => 'ecole.example.test',
        'relais' => 'relais.example.test',
    ]);

    $connexionA = (string) Str::uuid();
    $connexionB = (string) Str::uuid();

    $nouvelleSession = fn () => new Store('test', new ArraySessionHandler(120));

    // 1. Ouverture sur l'hôte site (avec preuve admin + connexion.id A)
    $reqSite = Request::create('https://preprod.example.test/admin/catalogue/sites/'.$site->id.'/intervenir', 'POST');
    $reqSite->setLaravelSession($nouvelleSession());
    $reqSite->session()->put(preuveDeSecondFacteur($decideur));
    $reqSite->session()->put('connexion', ['id' => $connexionA, 'hote' => 'preprod.example.test']);
    $reqSite->setUserResolver(fn () => $decideur);

    $intervention = InterventionAdmin::ouvrir($reqSite, $decideur, $site, 'Support trois hôtes');

    // 2. Lecture sur l'hôte école avec sa propre session vide mais la même connexion.id A
    $reqEcoleA = Request::create('https://ecole.example.test/640007/page-publique', 'GET');
    $reqEcoleA->setLaravelSession($nouvelleSession());
    $reqEcoleA->session()->put('connexion', ['id' => $connexionA, 'hote' => 'ecole.example.test']);
    $reqEcoleA->setUserResolver(fn () => $decideur);

    $activeA = InterventionAdmin::active($reqEcoleA, $decideur);
    expect($activeA?->id)->toBe($intervention->id);

    // 3. Un autre navigateur du même admin (connexion.id B) n'hérite pas de l'intervention
    $reqEcoleB = Request::create('https://ecole.example.test/640007/page-publique', 'GET');
    $reqEcoleB->setLaravelSession($nouvelleSession());
    $reqEcoleB->session()->put('connexion', ['id' => $connexionB, 'hote' => 'ecole.example.test']);
    $reqEcoleB->setUserResolver(fn () => $decideur);

    expect(InterventionAdmin::active($reqEcoleB, $decideur))->toBeNull();

    // 4. Sortie depuis l'hôte école ferme l'intervention en base et nettoie le cache
    $fermee = InterventionAdmin::quitter($reqEcoleA, $decideur);
    expect($fermee?->id)->toBe($intervention->id)
        ->and($intervention->refresh()->ended_at)->not->toBeNull()
        ->and(InterventionAdmin::active($reqEcoleA, $decideur))->toBeNull();

    // 5. Une déconnexion (oublierConnexion) révoque aussi l'accès sur l'hôte école
    $intervention2 = InterventionAdmin::ouvrir($reqSite, $decideur, $site);
    expect(InterventionAdmin::active($reqEcoleA, $decideur)?->id)->toBe($intervention2->id);
    InterventionAdmin::oublierConnexion($connexionA);
    expect(InterventionAdmin::active($reqEcoleA, $decideur))->toBeNull();
});

test('porte d’entrée professionnelle espace écoles : habillage pro sur /login?espace=ecole et écran vide structuré', function () {
    // 1. /login avec contexte espace école : habillage B2B sans menu annuaire grand public, et liens pro cohérents
    $this->get(route('login', ['espace' => 'ecole']))
        ->assertOk()
        ->assertSeeText('Espace écoles')
        ->assertSeeText('Mon compte NTanova')
        ->assertSeeText('Je représente une école')
        ->assertSee('href="'.e(route('register', ['espace' => 'ecole'])).'"', false)
        ->assertSee('href="'.e(route('password.request', ['espace' => 'ecole'])).'"', false)
        ->assertDontSeeText('Écoles et formations')
        ->assertDontSeeText('S’orienter');

    // 1b. Inscription et mot de passe oublié conservent l'habillage pro quand on vient de l'espace écoles
    $this->get(route('register', ['espace' => 'ecole']))
        ->assertOk()
        ->assertSeeText('Espace écoles')
        ->assertSee('href="'.e(route('login', ['espace' => 'ecole'])).'"', false)
        ->assertDontSeeText('Écoles et formations');

    $this->get(route('password.request', ['espace' => 'ecole']))
        ->assertOk()
        ->assertSeeText('Espace écoles')
        ->assertSee('href="'.e(route('login', ['espace' => 'ecole'])).'"', false)
        ->assertDontSeeText('Écoles et formations');

    // 2. /login avec url.intended visant /mon-ecole : bascule aussi en mode pro
    $this->withSession(['url.intended' => url('/mon-ecole/640007/page-publique')])
        ->get(route('login'))
        ->assertOk()
        ->assertSeeText('Mon compte NTanova')
        ->assertDontSeeText('Écoles et formations');

    // 3. Vue portail ecole.portail : rendu B2B propre
    $site = Campus::factory()->publiee()->create(['public_number' => 640008, 'public_slug' => 'ecole-portail']);
    $userSansEcole = User::factory()->create();
    $this->actingAs($userSansEcole);
    $vueEntree = view('ecole.entree', ['ecoles' => collect(), 'fonctions' => collect()])->render();
    expect($vueEntree)
        ->toContain('Aucun établissement rattaché à ce compte')
        ->toContain('J’ai reçu une invitation')
        ->toContain('Représenter une école');

    // 4. Pied de page public : double entrée grand public et côté professionnel
    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder(['class="pied-accueil"', 'Votre école sur NTanova', 'Ouvrir l’espace écoles', 'Grand public', 'Établissements', 'Fiabilité', 'NTanova'], false);
});

test('le portail commun parle des services scolaires seulement quand ils sont ouverts', function () {
    $url = route('login', ['espace' => 'ecole']);
    config(['scolarite.fictif' => false]);
    $this->get($url)->assertOk()->assertSeeText('votre compte personnel NTanova')
        ->assertDontSeeText('le suivi de votre enfant')->assertDontSeeText('Gérez votre page');
    config(['scolarite.fictif' => true, 'scolarite.etudiant' => true, 'scolarite.professeur' => true, 'scolarite.famille' => true]);
    $this->get($url)->assertOk()->assertSeeText('vos cours, le suivi de votre enfant ou les outils de votre équipe')
        ->assertSeeText('Je représente une école');
    $this->get(route('login'))->assertDontSeeText('le suivi de votre enfant');
});
