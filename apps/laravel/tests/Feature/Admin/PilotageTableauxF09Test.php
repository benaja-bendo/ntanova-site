<?php

use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Relais\GererPaieRelais;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Role;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RelayMission;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('F09.1 : chaque nombre de l’accueil concorde avec sa liste, et les soldes incluent les annulations', function () {
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);
    $decideur = agentInterne('decideur');
    $relais = User::factory()->create();
    Role::Relais->preparer();
    $relais->assignRole(Role::Relais->value);

    // 1 brouillon, 1 publié, 1 retiré
    $brouillon = Campus::factory()->brouillon()->create(['city' => 'Pointe-Noire']);
    $publie = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 790101, 'public_slug' => 'ecole-f091', 'city' => 'Pointe-Noire']);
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

    // Le retrait et la candidature sont à vérifier, un relevé est à relire ; celui qui attend une précision attend le relais.
    $lu = app(DemandesATraiter::class)->lire($admin, $admin->gestesInternes());
    expect($lu['nombres'])->toBe(['tout' => 3, 'relire' => 1, 'publier' => 0, 'verifier' => 2, 'messages' => 0])
        ->and($lu['lignes']->pluck('cle')->map(fn (string $cle): string => explode('.', $cle)[0])->all())->toBe(['rubriques', 'releves', 'candidatures']);

    // Les brouillons et le solde ont leur page ; une visite confiée n'en a plus.
    ouvrirEnInterne($admin, route('admin.catalogue.index', ['statut' => 'brouillon']))->assertOk()->assertSeeText('1 lieu');
    $this->get(route('admin.paie.index'))->assertRedirect(route('admin.relais').'#a-payer');
    $this->get(route('admin.relais'))->assertOk()->assertSeeText("Il reste 600\u{A0}FCFA à verser à 1 relais.");

    // Annulation du versement -> solde remonte immédiatement à 1 000 FCFA
    $paie->annulerVersement($decideur, $vers->id, 'Erreur de saisie');
    $this->get(route('admin.relais'))->assertOk()->assertSeeText("Il reste 1\u{A0}000\u{A0}FCFA à verser à 1 relais.");

    $this->get(route('admin'))->assertOk()->assertSeeText('Retrait demandé')->assertSeeText($publie->institution->name);

    $this->get(route('admin.rubriques.index', ['urgent' => 1]))
        ->assertOk()
        ->assertSeeText($publie->institution->name);
});

it('F09.2 : un rôle restreint ne voit aucune demande ni aucun nombre hors de ses permissions', function () {
    $assistance = agentInterne('assistance');
    $decideur = agentInterne('decideur');
    Campus::factory()->brouillon()->create();
    SchoolReport::factory()->create(['status' => 'soumis']);

    RelayApplication::factory()->create();
    PublicRequest::factory()->create();
    $aide = AccessCase::factory()->create();

    $sources = fn (User $agent): array => app(DemandesATraiter::class)->lire($agent, $agent->gestesInternes())['lignes']->pluck('cle')->map(fn (string $cle): string => explode('.', $cle)[0])->all();
    expect($sources($assistance))->toBe(['assistance'])->and($sources($decideur))->toBe(['releves']);

    ouvrirEnInterne($assistance, route('admin'))->assertOk()
        ->assertSee('data-demande="assistance.'.$aide->id.'"', false)
        ->assertDontSeeText('École des Plateaux')->assertDontSeeText('Du côté des écoles')->assertDontSee(route('admin.catalogue.index'));
});

it('F09.3 : l’espace école sépare questions à traiter, questions non lues et précisions attendues sur son seul périmètre', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 790301, 'public_slug' => 'ecole-f093']);
    $autreSite = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 790302, 'public_slug' => 'autre-f093']);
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

    // La question et la précision demandent chacune un geste ; la question à laquelle répondre n'est pas redite « non lue ».
    $this->actingAs($directeur->user)->get(route('ecole.page.espace', $site->public_number))
        ->assertOk()
        ->assertSeeText('Une question attend votre réponse')
        ->assertDontSeeText('non lue')
        ->assertSeeText('NTanova a une question sur');

    // Ouverte sans réponse : elle attend toujours, mais elle est lue.
    $this->get(route('ecole.page.questions.lire', [$site->public_number, $question]))->assertOk();
    $this->get(route('ecole.page.espace', $site->public_number))
        ->assertOk()
        ->assertSeeText('Une question attend votre réponse');
});

it('F09.4 (non-régression Test 4) : après diffusion d’un retrait urgent, les compteurs et chaque lien de destination concordent avant et après constat', function () {
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    $site = Campus::factory()->publiee()->enRelecture()->create([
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

    // 3. Le contrôle automatique la suit : elle a quitté l'accueil, et se retrouve dans l'historique et parmi les retraits.
    expect(app(DemandesATraiter::class)->lire($admin, $admin->gestesInternes())['nombres']['tout'])->toBe(0);
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get(route('admin.rubriques.index', ['urgent' => 1]))->assertOk()->assertSeeText($site->institution->name)->assertSeeText('Filtre actif : retraits urgents uniquement');
    $this->get(route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1]))->assertOk()->assertSeeText($site->institution->name);

    // 4. Après le contrôle réussi, elle n'est plus à vérifier nulle part
    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
    Http::fake([$url => Http::response('<main><article data-fiche="790401" data-version-page="2">Pointe-Noire sans téléphone</article></main>', 200)]);
    config(['app.url' => 'http://127.0.0.1:8000']);
    expect(app(ConstaterRubrique::class)->handle($urgence->fresh()))->toBeTrue();

    expect($urgence->fresh()->status)->toBe('constatee')->and(app(DemandesATraiter::class)->lire($admin, $admin->gestesInternes())['nombres']['tout'])->toBe(0);
    $this->get(route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1]))->assertOk()->assertSeeText('Aucun changement');
});

it('F09.5 : chaque lien affiché sur /admin est accessible (HTTP 200) pour chacun des 7 rôles internes sans aucun 403 ni compteur hors périmètre', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 790501, 'public_slug' => 'ecole-f095', 'city' => 'Pointe-Noire']);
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
        $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
        foreach ($page->querySelectorAll('main a[href]') as $lien) {
            $this->get($lien->getAttribute('href'))->assertOk();
        }
    }

    // Qui publie seulement voit le retrait accepté : ni celui qui est à relire, ni celui que le contrôle suit.
    expect(app(DemandesATraiter::class)->lire($publieur, $publieur->gestesInternes())['lignes']->pluck('cle')->all())->toBe(['rubriques.'.$uAcceptee->id]);
});

it('F09.6 : l’historique pagine au-delà de 60 entrées sans perte et conserve le filtre urgent', function () {
    $admin = agentInterne('administrateur');
    $decideur = agentInterne('decideur');
    $site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 790601, 'public_slug' => 'ecole-f096', 'city' => 'Pointe-Noire']);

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
        ->assertSeeText('65 changements')
        ->assertSee('name="urgent" value="1" checked', false);

    // La 3e page (25 par page -> 51..65) est bien accessible sans coupure à 50 ou 60
    $this->get(route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1, 'page' => 3]))
        ->assertOk()
        ->assertSeeText('65 changements')
        ->assertSeeText($site->institution->name);
});

it('F09.7 : l’accueil reste borné en nombre de requêtes SQL même sur un catalogue chargé', function () {
    $fondateur = agentInterne('fondateur');
    Campus::factory()->count(15)->publiee()->enRelecture()->create();

    DB::enableQueryLog();
    DB::flushQueryLog();
    $debut = microtime(true);
    ouvrirEnInterne($fondateur, route('admin'))->assertOk();
    $dureeMs = (microtime(true) - $debut) * 1000;
    $requetes = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($requetes)->toBeLessThanOrEqual(40)
        ->and($dureeMs)->toBeLessThan(2000);
});
