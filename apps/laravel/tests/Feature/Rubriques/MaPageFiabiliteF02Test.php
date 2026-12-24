<?php

use App\Actions\Formations\PublierFormation;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\SimulerModelesPublication;
use App\Actions\Pilotage\IndicateursAdmin;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

it('F02.1 : portée commune sur multisite (ETB-03), statut exact sur brouillon et date d’accord jamais pré-remplie', function () {
    $ecole = Institution::factory()->create(['name' => 'Université Multisite ETB-03', 'kind' => 'privee']);
    $centre = Campus::factory()->publiee()->for($ecole)->create(['label' => 'Centre', 'public_number' => 720101, 'public_slug' => 'etb03-centre', 'city' => 'Pointe-Noire']);
    $nord = Campus::factory()->publiee()->for($ecole)->create(['label' => 'Nord', 'public_number' => 720102, 'public_slug' => 'etb03-nord', 'city' => 'Pointe-Noire']);
    $temoin = Campus::factory()->publiee()->create(['label' => 'Témoin Extérieur', 'public_number' => 720103, 'public_slug' => 'temoin-ext', 'city' => 'Brazzaville']);

    $dirSite = SchoolMembership::factory()->directeurDuSite($centre)->create();
    $dirGeneral = SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');
    $jour = ContenuRubrique::jour();

    // Un directeur limité au site Centre ne peut pas modifier le mot commun quand un site Nord existe
    $this->actingAs($dirSite->user)
        ->post(route('ecole.rubriques.enregistrer', [$dirSite, $centre, 'mot_direction']), [
            'statement_body' => 'Tentative locale interdite',
            'statement_stated_on' => $jour,
        ])
        ->assertForbidden();

    // La direction générale voit les autres sites affectés et propage le mot commun aux deux sites
    $this->actingAs($dirGeneral->user)
        ->get(route('ecole.rubriques.site', [$dirGeneral, $centre, 'mot_direction']))
        ->assertRedirect();
    $this->get(route('ecole.page.rubrique', [$centre->public_number, 'mot-de-la-direction']))
        ->assertOk()
        ->assertSeeText('Nord');

    $this->post(route('ecole.rubriques.enregistrer', [$dirGeneral, $centre, 'mot_direction']), [
        'statement_body' => 'Mot commun officiel Centre et Nord.',
        'statement_stated_on' => $jour,
    ])->assertRedirect();

    $prop = CampusSectionProposal::query()->where('campus_id', $centre->id)->sole();
    app(SuivreRubrique::class)->agir($decideur, $centre->id, $prop->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($publieur, $centre->id, $prop->id, 2);

    expect($centre->fresh()->statement_body)->toBe('Mot commun officiel Centre et Nord.')
        ->and($nord->fresh()->statement_body)->toBe('Mot commun officiel Centre et Nord.')
        ->and($temoin->fresh()->statement_body)->toBeNull();

    // Sur un brouillon, Ma page n'affiche jamais « Publié » pour un champ renseigné
    $brouillon = Campus::factory()->create(['publication' => Publication::Brouillon, 'public_number' => null, 'public_slug' => null, 'city' => 'Dolisie', 'landmark' => 'Face gare']);
    $relecteur = agentInterne('relecteur');
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))
        ->get(route('admin.rubriques.ma-page', $brouillon))
        ->assertOk()
        ->assertSeeText('Brouillon (non publié)')
        ->assertDontSeeText('Visible sur la page');

    // En admin actualités, la date d'accord n'est jamais pré-remplie
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))
        ->get(route('admin.rubriques.site', [$centre, 'actualites']))
        ->assertOk()
        ->assertSee('name="accord_le" value=""', false);
});

it('F02.2 : aperçu fidèle (Conversation, 18 h 30, Groupe complet, prévisualisation brouillon) et constat sans faux succès', function () {
    $site = Campus::factory()->publiee()->create([
        'label' => 'Centre Anglais ETB-02',
        'public_number' => 720201,
        'public_slug' => 'centre-anglais-etb02',
        'city' => 'Pointe-Noire',
        'page_version' => 1,
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    $formation = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation',
        'title' => 'Anglais adulte',
        'public_code' => 'anglais-adulte',
        'sessions' => [
            [
                'code' => 'conversation-soir',
                'title' => 'Conversation',
                'full' => true,
                'starts_on' => '2027-01-12',
                'ends_on' => null,
                'slots' => [['day' => 2, 'start' => '18:30', 'end' => '20:00']],
            ],
            [
                'code' => 'debutants-soir',
                'title' => 'Débutants du soir',
                'full' => false,
                'starts_on' => null,
                'ends_on' => null,
                'slots' => [],
            ],
        ],
    ]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    // L'aperçu famille réutilise le rendu public : montre Conversation, 18 h 30, Groupe complet et Débutants du soir
    $this->actingAs($mandat->user)
        ->get(route('ecole.page.apercu', ['numero' => (string) $site->public_number, 'formation' => 'anglais-adulte', 'groupe' => 'conversation-soir']))
        ->assertOk()
        ->assertSeeText('Conversation')
        ->assertSeeText('18 h 30')
        ->assertSeeText('Groupe complet')
        ->assertSeeText('Débutants du soir');

    // Prévisualiser une modification candidate sans altérer la page publique
    $prop = app(ProposerRubrique::class)->enregistrer($mandat->user, $site->id, 'localisation', $mandat->id, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Nouveau repère candidat non publié',
    ]);

    $this->actingAs($mandat->user)
        ->get(route('ecole.page.apercu', ['numero' => (string) $site->public_number, 'proposition' => $prop->id]))
        ->assertOk()
        ->assertSeeText('Prévisualisation de votre modification (brouillon privé, non partageable)')
        ->assertSeeText('Nouveau repère candidat non publié');

    auth()->logout();
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertDontSeeText('Nouveau repère candidat non publié');

    // Approbation + diffusion de la rubrique -> statut diffusee (à vérifier)
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');
    app(SuivreRubrique::class)->agir($decideur, $site->id, $prop->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($publieur, $site->id, $prop->id, 2);

    expect($prop->fresh()->status)->toBe('diffusee');

    // Constat avec ancienne réponse servie (v1 au lieu de v2) puis rétablissement en v2
    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
    Http::fake([
        $url => Http::sequence()
            ->push('<main><article data-fiche="720201" data-version-page="1">Pointe-Noire ancien contenu</article></main>', 200)
            ->push('<main><article data-fiche="720201" data-version-page="2">Pointe-Noire · Nouveau repère candidat non publié</article></main>', 200),
    ]);

    config(['app.url' => 'http://127.0.0.1:8000']);
    Log::spy();
    expect(app(ConstaterRubrique::class)->handle($prop->fresh()))->toBeFalse();
    $prop->refresh();
    expect($prop->status)->toBe('diffusee')
        ->and($prop->check_attempts)->toBe(1)
        ->and($prop->etat())->toStartWith('À vérifier, nouvel essai à ')->and($prop->etat(true))->toStartWith('Pas encore visible, nouvel essai à ');
    Log::shouldHaveReceived('log')->withArgs(fn (string $niveau, string $message, array $contexte): bool => str_contains($contexte['raison'], 'Ancienne version'));

    // Rétablissement de la bonne réponse (v2 avec le nouveau repère) : reprise via pages:constater -> constatee
    $this->travel(5)->minutes();
    $code = Artisan::call('pages:constater');
    expect($code)->toBe(0);
    $prop->refresh();
    expect($prop->status)->toBe('constatee')
        ->and($prop->observed_at)->not->toBeNull()
        ->and($prop->etat(true))->toStartWith('En ligne, vérifié à ');
});

it('F02.3 : une proposition d’horaires en échec ne bloque pas une formation ni une rubrique, les compteurs concordent et un contrôle tardif ne recouvre pas un retrait', function () {
    $site = Campus::factory()->publiee()->create([
        'public_number' => 720301,
        'public_slug' => 'ecole-f023',
        'city' => 'Pointe-Noire',
        'page_version' => 2,
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    // Laisser une proposition d'horaires en échec
    $horaireEchec = PageProposal::factory()->for($site)->create([
        'institution_id' => $site->institution_id,
        'membership_id' => $mandat->id,
        'author_id' => $mandat->user_id,
        'base_version' => 1,
        'shifts' => ['soir'],
        'status' => 'echec',
        'decided_by' => $decideur->id,
        'decided_at' => now(),
    ]);

    // Créer un accord téléphone en attente pour vérifier le regroupement des 4 circuits dans Ma page
    $accordAttente = PublicationAgreement::factory()->for($site)->create([
        'membership_id' => $mandat->id,
        'author_id' => $mandat->user_id,
        'section' => RubriquePublique::Telephone,
        'status' => 'soumis',
        'payload' => ['numero' => '242061234567'],
    ]);

    // Créer une proposition de formation approuvée
    $formationProp = (new ProgramProposal)->forceFill([
        'id' => (string) Str::uuid(),
        'request_id' => (string) Str::uuid(),
        'campus_id' => $site->id,
        'institution_id' => $site->institution_id,
        'operation' => 'creer',
        'author_id' => $mandat->user_id,
        'confirmed_by' => $mandat->user_id,
        'membership_id' => $mandat->id,
        'membership_revision' => $mandat->revision,
        'base_version' => 2,
        'revision' => 2,
        'status' => 'acceptee',
        'decided_by' => $decideur->id,
        'decided_at' => now(),
        'proposed_at' => now(),
        'payload' => [
            'apres' => [
                'cycle' => 'autre_formation',
                'title' => 'Cours d’anglais du soir',
                'diploma' => 'certificat',
                'duration' => 4,
                'duration_unit' => 'mois',
                'schedules' => ['soir'],
                'sessions' => [],
            ],
        ],
    ]);
    $formationProp->save();

    // Ma page affiche les suivis des différents circuits dans le même bloc
    $this->actingAs($mandat->user)
        ->get(route('ecole.page.hub', $site->public_number))
        ->assertOk()
        ->assertSeeText('Vos demandes (3)')
        ->assertSeeText('Horaires · Le soir')
        ->assertSeeText('Téléphone public')
        ->assertSeeText('Formations et groupes');

    // Publier la formation malgré l'horaire en échec : ne doit PAS bloquer !
    app(PublierFormation::class)->handle($publieur, $site->id, $formationProp->id, 2);
    expect($formationProp->fresh()->status)->toBe('diffusee')
        ->and($site->programs()->actifs()->where('title', 'Cours d’anglais du soir')->exists())->toBeTrue();

    // Publier une rubrique puis retirer le site : un constat tardif ne recouvre jamais le retrait
    $site->refresh();
    $propRubrique = app(ProposerRubrique::class)->enregistrer($mandat->user, $site->id, 'localisation', $mandat->id, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Repère avant retrait',
    ]);
    app(SuivreRubrique::class)->agir($decideur, $site->id, $propRubrique->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($publieur, $site->id, $propRubrique->id, 2);
    $clicheAvantRetrait = $propRubrique->fresh();

    $site->refresh();
    app(ChangerPublication::class)->handle($publieur, $site->id, $site->page_version, 'Retrait volontaire test', true);

    expect($propRubrique->fresh()->status)->toBe('remplacee')
        ->and(app(ConstaterRubrique::class)->handle($clicheAvantRetrait))->toBeFalse()
        ->and($propRubrique->fresh()->status)->toBe('remplacee');
});

it('F02.4 : historique filtrable admin/école et simulation séparée des trois modèles de publication', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 720401, 'public_slug' => 'ecole-f024', 'city' => 'Pointe-Noire']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $relecteur = agentInterne('relecteur');

    app(ProposerRubrique::class)->enregistrer($mandat->user, $site->id, 'localisation', $mandat->id, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Repère historique test',
    ]);

    // Historique admin filtrable par site et circuit
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))
        ->get(route('admin.historique', ['site' => $site->id, 'circuit' => 'rubriques', 'origine' => 'ecole']))
        ->assertOk()
        ->assertSeeText('Localisation')
        ->assertSeeText('Ouvrir pour corriger ou retirer');

    // Historique communicable côté école
    $this->actingAs($mandat->user)
        ->get(route('ecole.page.historique', $site->public_number))
        ->assertOk()
        ->assertSeeText('Historique de Ma page')
        ->assertSeeText('Localisation');

    // Simulation séparée des 3 modèles (F02-C) sans altérer le circuit C19/V20 actif
    $simulation = (new SimulerModelesPublication)->simuler();
    expect($simulation['relecture_prealable']['erreurs_exposees'])->toBe(0)
        ->and($simulation['relecture_prealable']['erreurs_arretees'])->toBe(6)
        ->and($simulation['diffusion_immediate']['erreurs_exposees'])->toBe(5)
        ->and($simulation['mixte_strict']['erreurs_exposees'])->toBe(0)
        ->and($simulation['mixte_strict']['decisions_manuelles'])->toBe(5)
        ->and($simulation['mixte_strict']['erreurs_arretees'])->toBe(6);
});

it('F02.5 : constat anonyme d’une première publication (même sans rubrique supplémentaire), échec sur HTML périmé puis reprise réussie', function () {
    $fondateur = agentInterne('fondateur');
    $site = Campus::factory()->brouillon()->create([
        'city' => 'Dolisie',
        'landmark' => 'En face de la mairie fictive',
        'shifts' => [],
        'page_version' => 0,
    ]);

    // Première publication D1 avec 0 proposition de rubrique supplémentaire (le repère + ville + identité suffisent)
    $publier = app(PublierBrouillon::class);
    $candidat = $publier->preparer($fondateur, $site->id, [
        'source_origin' => 'fondateur',
        'source_label' => 'Répertoire local Dolisie',
        'source_reference' => 'SECRET-REF-F025',
        'scope_note' => 'Fiche minimale sans rubrique supplémentaire',
        'reason' => 'Première publication directe test F02.5',
        'propositions' => [],
    ]);
    $publie = $publier->deciderEtPublier($fondateur, $candidat->id, $candidat->revision, true);
    $candidat->refresh();

    expect($candidat->status)->toBe('publiee')
        ->and($candidat->observed_at)->toBeNull()
        ->and($candidat->check_attempts)->toBe(0);

    config(['app.url' => 'http://127.0.0.1:8000']);
    // Visible comme pas encore vérifiée dans le tableau de bord et l'historique
    $blocsAvant = collect(app(IndicateursAdmin::class)->calculer($fondateur)['blocs'])->keyBy('cle');
    $detailAttente = collect($blocsAvant['modifications']['details'])->firstWhere('libelle', 'À vérifier, contrôle prévu');
    expect($detailAttente['valeur'])->toBe(1);

    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('admin.historique', ['circuit' => 'premiere', 'statut' => 'diffusee']))
        ->assertOk()
        ->assertSeeText('Répertoire local Dolisie')
        ->assertSeeText('Vérifier maintenant');

    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$publie->public_slug, $publie->public_number], false).'/';
    Http::fake([
        $url => Http::sequence()
            // 1. Version périmée (v0 au lieu de v1) -> échec
            ->push('<main><article data-fiche="'.$publie->public_number.'" data-version-page="0">'.$publie->institution->name.' Dolisie En face de la mairie fictive</article></main>', 200)
            // 2. Fuite de la référence privée -> échec
            ->push('<main><article data-fiche="'.$publie->public_number.'" data-version-page="1">'.$publie->institution->name.' Dolisie En face de la mairie fictive SECRET-REF-F025</article></main>', 200)
            // 3. Page anonyme exacte conforme -> constatee
            ->push('<main><article data-fiche="'.$publie->public_number.'" data-version-page="1">'.$publie->institution->name.' Dolisie En face de la mairie fictive</article></main>', 200),
    ]);

    // 1. Échec sur version périmée via pages:constater
    $raison = fn (string $attendue) => Log::shouldHaveReceived('log')->withArgs(fn (string $niveau, string $message, array $contexte): bool => str_contains($contexte['raison'], $attendue));
    Log::spy();
    expect(Artisan::call('pages:constater'))->toBe(0);
    $candidat->refresh();
    expect($candidat->status)->toBe('publiee')
        ->and($candidat->check_attempts)->toBe(1)
        ->and($candidat->observed_at)->toBeNull();
    $raison('Ancienne version');

    // L'historique dit la phrase et garde le bouton de secours ; la raison reste dans le journal du serveur.
    $this->get(route('admin.historique', ['circuit' => 'premiere', 'statut' => 'diffusee']))
        ->assertOk()
        ->assertSeeText($candidat->etat())
        ->assertDontSeeText('Ancienne version')
        ->assertSeeText('Vérifier maintenant');

    // 2. Échec sur fuite de référence privée
    expect(app(ConstaterPublicationBrouillon::class)->handle($candidat))->toBeFalse();
    $candidat->refresh();
    expect($candidat->status)->toBe('publiee')
        ->and($candidat->check_attempts)->toBe(2);
    $raison('Fuite détectée');

    // 3. Reprise depuis l'action d'administration (origine locale autorisée) -> constatee
    $this->post(route('admin.catalogue.publier.constater', [$publie, $candidat]))
        ->assertRedirect()
        ->assertSessionHas('status', $candidat->refresh()->etat().'.');
    expect($candidat->etat())->toStartWith('En ligne, vérifié à ');

    expect($candidat->status)->toBe('constatee')
        ->and($candidat->check_attempts)->toBe(3)
        ->and($candidat->observed_at)->not->toBeNull();

    // L'historique affiche l'heure de la vérification et le compteur d'attente/échec retombe à 0
    $this->get(route('admin.historique', ['circuit' => 'premiere', 'statut' => 'constatee']))
        ->assertOk()
        ->assertSeeText($candidat->etat());

    $blocsApres = collect(app(IndicateursAdmin::class)->calculer($fondateur)['blocs'])->keyBy('cle');
    $detailAttenteApres = collect($blocsApres['modifications']['details'])->firstWhere('libelle', 'À vérifier, contrôle prévu');
    $detailEchecApres = collect($blocsApres['modifications']['details'])->firstWhere('libelle', 'À vérifier, pas encore visibles');
    expect($detailAttenteApres['valeur'])->toBe(0)
        ->and($detailEchecApres['valeur'])->toBe(0);
});
