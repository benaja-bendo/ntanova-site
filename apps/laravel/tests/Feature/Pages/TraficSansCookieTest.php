<?php

use App\Enums\MesureTrafic;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('compte les visites publiques côté serveur sans cookie, sans doublon de redirection et sans compter les robots', function () {
    $ecole = Institution::factory()->create(['name' => 'Lycée des Savanes']);
    $site = Campus::factory()->for($ecole)->publiee()->create([
        'public_number' => 715001,
        'public_slug' => 'lycee-des-savanes',
        'city' => 'Pointe-Noire',
    ]);

    $this->get('/')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/')->assertOk();
    $this->get('/ecoles/')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/ecoles/?q=anglais')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/ecoles/?vue=carte')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get($site->adressePublique().'/')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/villes/')->assertOk();
    $this->get('/orienter/')->assertOk();
    $this->get('/pour-les-ecoles/')->assertOk();
    $this->get('/methode/')->assertOk();

    // Robots, préchargements, requêtes fetch()/XHR, HEAD et 404 ne sont jamais comptés.
    $this->flushHeaders()->withHeader('User-Agent', 'Googlebot/2.1 (+http://www.google.com/bot.html)')->get($site->adressePublique().'/')->assertOk();
    $this->flushHeaders()->withHeader('User-Agent', 'WhatsApp/2.23.20 A')->get($site->adressePublique().'/')->assertOk();
    $this->flushHeaders()->withHeader('Sec-Purpose', 'prefetch')->get($site->adressePublique().'/')->assertOk();
    $this->flushHeaders()->withHeaders(['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'])->get($site->adressePublique().'/')->assertOk();
    $this->flushHeaders()->withHeaders(['Sec-Fetch-Mode' => 'same-origin', 'Sec-Fetch-Dest' => 'empty'])->get('/ecoles/')->assertOk();
    $this->flushHeaders()->head($site->adressePublique().'/')->assertOk();
    $this->flushHeaders()->get('/ecoles/inconnue-999999/')->assertNotFound();

    // Une vraie navigation navigateur (Sec-Fetch-Mode: navigate + Sec-Fetch-Dest: document) est bien comptée.
    $this->flushHeaders()
        ->withHeaders(['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'])
        ->get('/a-propos/')
        ->assertOk();

    // Une redirection 301 pour barre finale manquante ne compte pas de visite.
    config(['annuaire.barre_finale_en_test' => true]);
    $redirection = app(Kernel::class)->handle(Request::create('/ecoles/lycee-des-savanes-715001', 'GET'));
    expect($redirection->getStatusCode())->toBe(301);

    $jour = now('Africa/Brazzaville')->toDateString();
    $lignes = DB::table('public_traffic_daily')->where('day', $jour)->get()->keyBy('event_type');

    expect((int) $lignes[MesureTrafic::VisiteAccueil->value]->hits)->toBe(2)
        ->and((int) $lignes[MesureTrafic::VisiteAnnuaire->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::Recherche->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::VisiteCarte->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::VisiteFiche->value]->hits)->toBe(1)
        ->and($lignes[MesureTrafic::VisiteFiche->value]->campus_id)->toBe($site->id)
        ->and((int) $lignes[MesureTrafic::VisiteLieu->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::VisiteOrienter->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::VisitePourEcoles->value]->hits)->toBe(1)
        ->and((int) $lignes[MesureTrafic::VisiteEditoriale->value]->hits)->toBe(2);
});

it('enregistre les partages et clics contact sans cookie uniquement pour les pages publiées', function () {
    $publie = Campus::factory()->publiee()->create(['public_number' => 715010, 'public_slug' => 'centre-nord']);
    $brouillon = Campus::factory()->brouillon()->create(['public_number' => 715011, 'public_slug' => 'secret']);

    $this->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => '715010'])
        ->assertNoContent()
        ->assertHeaderMissing('Set-Cookie');
    $this->post('/mesure', ['evenement' => 'clic_contact', 'numero' => '715010'])
        ->assertNoContent()
        ->assertHeaderMissing('Set-Cookie');
    $this->post('/mesure', ['evenement' => 'clic_contact', 'numero' => '715010'])
        ->assertNoContent();

    // Un site brouillon ou inconnu répond 204 sans rien enregistrer ni révéler son existence.
    $this->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => '715011'])->assertNoContent();
    $this->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => '999999'])->assertNoContent();

    // Un robot sur /mesure n'est pas compté.
    $this->withHeader('User-Agent', 'curl/8.7.1')
        ->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => '715010'])
        ->assertNoContent();

    // Un événement ou numéro invalide est refusé.
    $this->post('/mesure', ['evenement' => 'visite_accueil', 'numero' => '715010'])->assertStatus(400);
    $this->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => 'abc'])->assertStatus(400);

    $this->assertDatabaseHas('public_traffic_daily', [
        'event_type' => MesureTrafic::PartageFiche->value,
        'campus_id' => $publie->id,
        'hits' => 1,
    ]);
    $this->assertDatabaseHas('public_traffic_daily', [
        'event_type' => MesureTrafic::ClicContact->value,
        'campus_id' => $publie->id,
        'hits' => 2,
    ]);
    $this->assertDatabaseMissing('public_traffic_daily', [
        'campus_id' => $brouillon->id,
    ]);
});

it('réserve le tableau de trafic à l’administration en 2FA et affiche les totaux de la période', function () {
    $ecole = Institution::factory()->create(['name' => 'Institut Océan']);
    $site = Campus::factory()->for($ecole)->publiee()->create([
        'public_number' => 715020,
        'public_slug' => 'institut-ocean',
        'city' => 'Pointe-Noire',
    ]);

    // Visite, recherche, partage et clic contact enregistrés.
    $this->get($site->adressePublique().'/')->assertOk();
    $this->get('/ecoles/?q=informatique')->assertOk();
    $this->post('/mesure', ['evenement' => 'partage_fiche', 'numero' => '715020'])->assertNoContent();
    $this->post('/mesure', ['evenement' => 'clic_contact', 'numero' => '715020'])->assertNoContent();

    // Refus anonyme, compte simple, et admin sans preuve 2FA en session.
    $this->get(route('admin.trafic.index'))->assertRedirect(route('login'));
    $visiteur = User::factory()->create();
    $this->actingAs($visiteur)->get(route('admin.trafic.index'))->assertForbidden();
    $admin = agentInterne('administrateur');
    $this->actingAs($admin)->get(route('admin.trafic.index'))->assertRedirect(route('login'));

    // Accès autorisé pour un administrateur avec 2FA.
    $this->actingAs($admin)
        ->withSession(preuveDeSecondFacteur($admin))
        ->get(route('admin.trafic.index', ['periode' => 90]))
        ->assertOk()
        ->assertSeeText('Aujourd’hui, pour l’instant : 2 pages vues.');
    // Les listes s'arrêtent hier soir : demain, la page d'aujourd'hui y est.
    $this->travel(1)->days();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get(route('admin.trafic.index', ['periode' => 90]))->assertOk()
        ->assertSeeText('Institut Océan')->assertSee('/ecoles/institut-ocean-715020/');

    // La page confidentialité explique le comptage serveur sans cookie.
    $this->get('/confidentialite/')
        ->assertOk()
        ->assertSeeText('compteurs quotidiens agrégés côté serveur')
        ->assertSeeText('sans cookie')->assertSeeText('les mots que l’annuaire connaît déjà')
        ->assertSeeText('désactivée par défaut')->assertSee('data-retrait-parcours')
        ->assertSeeText('Arrêter et effacer mon choix')->assertDontSee('data-parcours=', false);
});

it('sépare les rubriques et les canaux sans doubler les vues ni mémoriser de texte libre', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 718601, 'public_slug' => 'rive-est']);
    Campus::factory()->brouillon()->create(['public_number' => 718602, 'public_slug' => 'rive-nord']);
    $rubrique = ['numero' => '718601', 'evenement' => 'rubrique', 'cible' => 'frais'];
    $this->post('/mesure', $rubrique)->assertNoContent()->assertHeaderMissing('Set-Cookie');
    $this->post('/mesure', $rubrique)->assertNoContent();
    $this->post('/mesure', ['evenement' => 'clic_contact', 'cible' => 'whatsapp'] + $rubrique)->assertNoContent();
    $this->post('/mesure', ['cible' => 'texte libre'] + $rubrique)->assertBadRequest();
    $this->post('/mesure', ['cible' => ['photos']] + $rubrique)->assertBadRequest();
    $this->post('/mesure', ['cible' => 'telephone'] + $rubrique)->assertBadRequest();
    $this->post('/mesure', ['evenement' => 'clic_contact'] + $rubrique)->assertBadRequest();
    $this->post('/mesure', ['numero' => '718602'] + $rubrique)->assertNoContent();
    $this->withHeader('User-Agent', 'Googlebot')->post('/mesure', $rubrique)->assertNoContent();
    $this->flushHeaders()->withHeader('Sec-Fetch-Site', 'cross-site')->post('/mesure', $rubrique)->assertForbidden();
    $this->assertDatabaseCount('public_interest_daily', 2);
    $this->assertDatabaseHas('public_interest_daily', ['campus_id' => $site->id, 'target' => 'frais', 'hits' => 2]);
    $this->assertDatabaseHas('public_interest_daily', ['campus_id' => $site->id, 'target' => 'whatsapp', 'hits' => 1]);
    $this->assertDatabaseCount('public_traffic_daily', 1);
    $this->assertDatabaseHas('public_traffic_daily', ['event_type' => 'clic_contact', 'hits' => 1]);
    $this->travel(1)->days();
    $admin = agentInterne('administrateur');
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get(route('admin.trafic.index'))
        ->assertOk()->assertSeeText(['Frais', 'WhatsApp']);
});

it('ne reçoit que des transitions entre étapes autorisées avec accord, hors des espaces privés', function () {
    $paire = ['evenement' => 'parcours', 'depuis' => 'recherche', 'vers' => 'fiche'];
    $this->get('/ecoles/?q=anglais')->assertOk()->assertSee('data-parcours="recherche"', false)->assertHeaderMissing('Set-Cookie');
    $this->get('/login')->assertDontSee('data-parcours=', false);
    $this->post('/mesure', $paire)->assertBadRequest();
    $paire['accord'] = 'oui';
    $this->post('/mesure', ['vers' => 'texte privé'] + $paire)->assertBadRequest();
    $this->post('/mesure', ['depuis' => 'administration'] + $paire)->assertBadRequest();
    $this->post('/mesure', ['numero' => '714012'] + $paire)->assertBadRequest();
    $this->post('/mesure', $paire)->assertNoContent()->assertHeaderMissing('Set-Cookie');
    $this->post('/mesure', $paire)->assertNoContent();
    $this->assertDatabaseCount('public_transitions_daily', 1);
    $this->assertDatabaseHas('public_transitions_daily', ['previous_step' => 'recherche', 'next_step' => 'fiche', 'hits' => 2]);
    $this->travel(1)->days();
    $admin = agentInterne('administrateur');
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get(route('admin.trafic.index'))
        ->assertOk()->assertSeeText('Recherche → Page d’école');
});
