<?php

use App\Actions\Pilotage\IndicateursAdmin;
use App\Actions\Relais\GererPaieRelais;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\RelayApplication;
use App\Models\RelayMission;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('F09.1 : chaque compteur du tableau de bord concorde exactement avec la file filtrée correspondante et les soldes incluent les annulations', function () {
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);
    $decideur = agentInterne('decideur');
    $relais = User::factory()->create();
    Role::Relais->preparer();
    $relais->assignRole(Role::Relais->value);

    // 1 brouillon, 1 publié, 1 retiré
    $brouillon = Campus::factory()->brouillon()->create(['city' => 'Pointe-Noire']);
    $publie = Campus::factory()->publiee()->create(['public_number' => 790101, 'public_slug' => 'ecole-f091', 'city' => 'Pointe-Noire']);
    Campus::factory()->retiree()->create(['city' => 'Pointe-Noire']);

    // 1 urgence en attente
    $urgence = new CampusSectionProposal;
    $urgence->forceFill([
        'campus_id' => $publie->id,
        'institution_id' => $publie->institution_id,
        'author_id' => $decideur->id,
        'section' => 'telephone',
        'operation' => 'retirer',
        'base_version' => 1,
        'status' => 'envoyee',
        'urgent' => true,
        'urgent_reason' => 'Numéro réattribué',
        'payload' => ['numero' => '242061112233'],
    ])->save();

    // 2 signalements (1 soumis, 1 precision)
    SchoolReport::factory()->create(['status' => 'soumis']);
    SchoolReport::factory()->create(['status' => 'precision']);

    // 1 candidature de relais qui attend une réponse, et une pour chaque autre état
    RelayApplication::factory()->create();
    RelayApplication::factory()->create(['status' => 'retiree']);
    foreach (['acceptee', 'refusee', 'suspendue'] as $etat) {
        RelayApplication::factory()->create(['status' => $etat, 'decided_by' => $decideur->id, 'decided_at' => now()]);
    }

    // 1 mission ouverte + gains/versement/annulation
    $mission = new RelayMission;
    $mission->relay_id = $relais->id;
    $mission->campus_id = $brouillon->id;
    $mission->city = 'Pointe-Noire';
    $mission->title = 'Vérifier le site';
    $mission->amount_xaf = 500;
    $mission->status = 'ouverte';
    $mission->assigned_by = $decideur->id;
    $mission->save();

    $paie = app(GererPaieRelais::class);
    $jour = now('Africa/Brazzaville')->toDateString();
    $paie->ajouterGain($decideur, ['relay_id' => $relais->id, 'amount_xaf' => 700, 'earned_on' => $jour, 'reason' => 'Gain A']);
    $paie->ajouterGain($decideur, ['relay_id' => $relais->id, 'amount_xaf' => 300, 'earned_on' => $jour, 'reason' => 'Gain B']);
    $vers = $paie->enregistrerVersement($decideur, ['relay_id' => $relais->id, 'amount_xaf' => 400, 'paid_on' => $jour]);

    $tableau = app(IndicateursAdmin::class)->calculer($admin);
    $parCle = collect($tableau['blocs'])->keyBy('cle');

    expect($parCle['urgences']['total'])->toBe(1)
        ->and($parCle['collecte']['total'])->toBe(2)
        ->and($parCle['sites_non_publies']['total'])->toBe(1)
        ->and($parCle['acces']['total'])->toBe(1)
        ->and(collect($parCle['acces']['details'])->firstWhere('libelle', 'Candidatures relais à examiner')['valeur'])->toBe(1)
        ->and($parCle['terrain']['total'])->toBe(1)
        ->and($parCle['terrain']['details'][0]['valeur'])->toBe('600 FCFA');

    // Annulation du versement -> solde remonte immédiatement à 1 000 FCFA
    $paie->annulerVersement($decideur, $vers->id, 'Erreur de saisie');
    $tableauApres = app(IndicateursAdmin::class)->calculer($admin);
    $parCleApres = collect($tableauApres['blocs'])->keyBy('cle');
    expect($parCleApres['terrain']['details'][0]['valeur'])->toBe('1 000 FCFA');

    // Accès HTTP au tableau de bord et à la file urgences filtrée
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get(route('admin'))
        ->assertOk()
        ->assertSeeText('Urgences (retraits immédiats)')
        ->assertSeeText('1 000 FCFA')
        ->assertSee(route('admin.rubriques.index', ['urgent' => 1]), false);

    $this->get(route('admin.rubriques.index', ['urgent' => 1]))
        ->assertOk()
        ->assertSeeText($publie->institution->name);
});

it('F09.2 : un rôle restreint ne voit aucun compteur ni chiffre hors de ses permissions', function () {
    $assistance = agentInterne('assistance');
    $decideur = agentInterne('decideur');
    Campus::factory()->brouillon()->create();
    SchoolReport::factory()->create(['status' => 'soumis']);

    $blocsAssistance = collect(app(IndicateursAdmin::class)->calculer($assistance)['blocs'])->pluck('cle')->all();
    expect($blocsAssistance)->toBe(['acces'])
        ->not->toContain('urgences', 'collecte', 'sites_non_publies', 'terrain', 'messages_publics');

    $this->actingAs($assistance)->withSession(preuveDeSecondFacteur($assistance))
        ->get(route('admin'))
        ->assertOk()
        ->assertSeeText('Accès, représentation et assistance')
        ->assertDontSeeText('Collecte et signalements')
        ->assertDontSeeText('Terrain et solde des relais');

    // Un décideur ne voit pas les files réservées aux accès/assistance ni les messages publics admin
    $blocsDecideur = collect(app(IndicateursAdmin::class)->calculer($decideur)['blocs'])->pluck('cle')->all();
    expect($blocsDecideur)->not->toContain('acces', 'messages_publics');
});

it('F09.3 : l’espace école sépare questions à traiter, questions non lues et précisions attendues sur son seul périmètre', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 790301, 'public_slug' => 'ecole-f093']);
    $autreSite = Campus::factory()->publiee()->create(['public_number' => 790302, 'public_slug' => 'autre-f093']);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    $question = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $visiteur->id]);
    // Une question d'un autre établissement ne doit jamais gonfler le compteur
    SchoolEnquiry::factory()->pourSite($autreSite)->create(['user_id' => $visiteur->id]);

    $propPrecision = app(ProposerRubrique::class)->enregistrer(
        $directeur->user,
        $site->id,
        'localisation',
        $directeur->id,
        ['city' => 'Pointe-Noire', 'landmark' => 'Face au grand marché'],
    );
    app(SuivreRubrique::class)->agir(
        agentInterne('relecteur'),
        $site->id,
        $propPrecision->id,
        null,
        ['geste' => 'preciser', 'revision' => 1, 'message' => 'Précisez le nom de la rue.'],
    );

    // Avant lecture : 1 à traiter · 1 non lue + 1 précision attendue
    $this->actingAs($directeur->user)->get(route('ecole.page.espace', $site->public_number))
        ->assertOk()
        ->assertSeeText('1 à traiter')
        ->assertSeeText('1 non lue')
        ->assertSeeText('1 précision(s) attendue(s) de votre école');

    // Après ouverture sans réponse : 1 à traiter reste, mais 0 non lue !
    $this->get(route('ecole.page.questions.lire', [$site->public_number, $question]))->assertOk();
    $this->get(route('ecole.page.espace', $site->public_number))
        ->assertOk()
        ->assertSeeText('1 à traiter')
        ->assertDontSeeText('1 non lue');
});

it('F09.4 (non-régression Test 4) : après diffusion d’un retrait urgent, les compteurs et chaque lien de destination concordent avant et après constat', function () {
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    $site = Campus::factory()->publiee()->create([
        'public_number' => 790401,
        'public_slug' => 'ecole-urgence-f094',
        'city' => 'Pointe-Noire',
        'public_phone' => '242061234567',
        'public_phone_agreed_on' => now('Africa/Brazzaville')->toDateString(),
        'page_version' => 1,
    ]);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();

    // 1. Retrait urgent déposé depuis Ma page -> masqué immédiatement du public et 1 urgence en attente
    $this->actingAs($directeur->user)->post(route('ecole.page.retrait-urgent', $site->public_number), [
        'rubrique' => 'telephone',
        'cible' => '242061234567',
        'motif' => 'Numéro réattribué (Test 4)',
    ])->assertRedirect();

    $urgence = CampusSectionProposal::query()->where('campus_id', $site->id)->where('urgent', true)->sole();
    $this->get($site->adressePublique().'/')->assertOk()->assertDontSee('242061234567');

    // 2. Approbation + diffusion -> statut diffusee (à constater)
    app(SuivreRubrique::class)->agir($decideur, $site->id, $urgence->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($publieur, $site->id, $urgence->id, 2);
    expect($urgence->fresh()->status)->toBe('diffusee');

    // 3. Sur /admin : En attente de décision = 0, Diffusées à constater = 1, et CHAQUE lien de destination affiche bien ce dossier !
    $tableau = app(IndicateursAdmin::class)->calculer($admin);
    $blocs = collect($tableau['blocs'])->keyBy('cle');
    expect($blocs['urgences']['total'])->toBe(1)
        ->and($blocs['urgences']['details'][0]['valeur'])->toBe(0)
        ->and($blocs['urgences']['details'][1]['valeur'])->toBe(1);

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get($blocs['urgences']['lien'])->assertOk()->assertSeeText($site->institution->name)->assertSeeText('Filtre actif : retraits urgents uniquement');
    $this->get($blocs['urgences']['details'][1]['lien'])->assertOk()->assertSeeText($site->institution->name);

    // 4. Après constat anonyme réussi -> le compteur d'urgences retombe à 0
    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
    Http::fake([$url => Http::response('<main><article data-fiche="790401" data-version-page="2">Pointe-Noire sans téléphone</article></main>', 200)]);
    config(['app.url' => 'http://127.0.0.1:8000']);
    expect(app(ConstaterRubrique::class)->handle($urgence->fresh()))->toBeTrue();

    $apresConstat = collect(app(IndicateursAdmin::class)->calculer($admin)['blocs'])->keyBy('cle');
    expect($apresConstat['urgences']['total'])->toBe(0);
});

it('F09.5 : chaque lien affiché sur /admin est accessible (HTTP 200) pour chacun des 7 rôles internes sans aucun 403 ni compteur hors périmètre', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 790501, 'public_slug' => 'ecole-f095', 'city' => 'Pointe-Noire']);
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    // 1 urgence envoyee (visible relecteur/decideur/admin, pas publication seule) + 1 urgence acceptee (visible par tous) + 1 urgence diffusee
    $uEnvoyee = new CampusSectionProposal;
    $uEnvoyee->forceFill([
        'campus_id' => $site->id,
        'institution_id' => $site->institution_id,
        'author_id' => $decideur->id,
        'section' => 'telephone',
        'operation' => 'retirer',
        'base_version' => 1,
        'status' => 'envoyee',
        'urgent' => true,
        'urgent_reason' => 'Urgence envoyée',
        'payload' => ['numero' => '242061110001'],
    ])->save();

    $uAcceptee = new CampusSectionProposal;
    $uAcceptee->forceFill([
        'campus_id' => $site->id,
        'institution_id' => $site->institution_id,
        'author_id' => $decideur->id,
        'decided_by' => $publieur->id,
        'decided_at' => now(),
        'section' => 'telephone',
        'operation' => 'retirer',
        'base_version' => 1,
        'status' => 'acceptee',
        'urgent' => true,
        'urgent_reason' => 'Urgence acceptée',
        'payload' => ['numero' => '242061110002'],
    ])->save();

    $uDiffusee = new CampusSectionProposal;
    $uDiffusee->forceFill([
        'campus_id' => $site->id,
        'institution_id' => $site->institution_id,
        'author_id' => $decideur->id,
        'decided_by' => $publieur->id,
        'decided_at' => now(),
        'published_by' => $publieur->id,
        'published_at' => now(),
        'section' => 'telephone',
        'operation' => 'retirer',
        'base_version' => 1,
        'status' => 'diffusee',
        'urgent' => true,
        'urgent_reason' => 'Urgence diffusée',
        'payload' => ['numero' => '242061110003'],
    ])->save();

    $roles = ['fondateur', 'administrateur', 'decideur', 'relecteur', 'publication', 'gestionnaire_acces', 'assistance'];
    foreach ($roles as $nomRole) {
        $agent = agentInterne($nomRole);
        $tableau = app(IndicateursAdmin::class)->calculer($agent);

        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
        $this->get(route('admin'))->assertOk();

        foreach ($tableau['blocs'] as $bloc) {
            $this->get($bloc['lien'])->assertOk();
            foreach ($bloc['details'] as $detail) {
                if ($detail['lien'] !== null) {
                    $this->get($detail['lien'])->assertOk();
                }
            }
        }
    }

    // Pour le rôle publication seul, seules les urgences acceptee + diffusee (2) sont comptées et visibles (pas envoyee)
    $blocsPub = collect(app(IndicateursAdmin::class)->calculer($publieur)['blocs'])->keyBy('cle');
    expect($blocsPub['urgences']['total'])->toBe(2)
        ->and($blocsPub['urgences']['details'][0]['valeur'])->toBe(1)
        ->and($blocsPub['urgences']['details'][1]['valeur'])->toBe(1);
});

it('F09.6 : l’historique pagine au-delà de 60 entrées sans perte et conserve le filtre urgent', function () {
    $admin = agentInterne('administrateur');
    $decideur = agentInterne('decideur');
    $site = Campus::factory()->publiee()->create(['public_number' => 790601, 'public_slug' => 'ecole-f096', 'city' => 'Pointe-Noire']);

    for ($i = 1; $i <= 65; $i++) {
        $p = new CampusSectionProposal;
        $p->forceFill([
            'campus_id' => $site->id,
            'institution_id' => $site->institution_id,
            'author_id' => $decideur->id,
            'decided_by' => $admin->id,
            'decided_at' => now(),
            'published_by' => $admin->id,
            'published_at' => now(),
            'section' => 'telephone',
            'operation' => 'retirer',
            'base_version' => 1,
            'status' => 'diffusee',
            'urgent' => true,
            'urgent_reason' => 'Retrait lot '.$i,
            'payload' => ['numero' => sprintf('24206120%04d', $i)],
        ])->save();
    }

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get(route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1]))
        ->assertOk()
        ->assertSeeText('Événements (65)')
        ->assertSee('name="urgent" value="1" checked', false);

    // La 3e page (25 par page -> 51..65) est bien accessible sans coupure à 50 ou 60
    $this->get(route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1, 'page' => 3]))
        ->assertOk()
        ->assertSeeText('Événements (65)')
        ->assertSeeText($site->institution->name);
});

it('F09.7 : le calcul du tableau de bord reste borné en nombre de requêtes SQL même sur un catalogue chargé', function () {
    $fondateur = agentInterne('fondateur');
    Campus::factory()->count(15)->publiee()->create();

    DB::enableQueryLog();
    DB::flushQueryLog();
    $debut = microtime(true);
    $tableau = app(IndicateursAdmin::class)->calculer($fondateur);
    $dureeMs = (microtime(true) - $debut) * 1000;
    $requetes = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($tableau['blocs'])->not->toBeEmpty()
        ->and($requetes)->toBeLessThanOrEqual(45)
        ->and($dureeMs)->toBeLessThan(2000);
});
