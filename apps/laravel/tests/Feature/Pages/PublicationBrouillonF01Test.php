<?php

use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Enums\Publication;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function creerFondateur(): User
{
    return agentInterne('fondateur');
}

it('F01.1 : fondateur prépare ETB-01 sans compte ni GPS, publie en deux gestes D1 puis ajoute une position carte', function () {
    $fondateur = creerFondateur();
    $adminOrdinaire = agentInterne('administrateur');

    // Création d'ETB-01 (Dolisie, sans compte, sans horaire, sans GPS) depuis le catalogue
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.creer'), [
            'nom' => 'École Primaire Synthétique Dolisie F01',
            'type' => 'privee',
            'libelle' => 'Site Dolisie Centre',
            'ville' => 'Dolisie',
            'quartier' => 'Centre-Ville',
            'source_origin' => 'institutionnel',
            'source_label' => 'Répertoire fictif 2026',
            'source_reference' => 'REF-FICTIVE-DOL-01',
            'source_date' => '2026-12-01',
        ])
        ->assertRedirect(route('admin.catalogue.site', $site = Campus::query()->whereHas('institution', fn ($q) => $q->where('name', 'École Primaire Synthétique Dolisie F01'))->firstOrFail()));
    expect($site->publication)->toBe(Publication::Publiee)
        ->and($site->public_number)->not->toBeNull()
        ->and($site->latitude)->toBeNull()
        ->and($site->longitude)->toBeNull()
        ->and($site->surveyed_at)->toBeNull();

    // Pour tester le circuit historique PublierBrouillon (reprise en brouillon), on replace ce site en brouillon (le numéro reste immuable).
    $site->forceFill(['publication' => Publication::Brouillon])->save();

    // La liste mène au dossier du brouillon, d'où sa page se prépare.
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('admin.catalogue.index', ['recherche' => 'Dolisie']))
        ->assertOk()
        ->assertSee(route('admin.catalogue.site', $site), false);
    $this->get(route('admin.catalogue.site', $site))->assertOk()->assertSee(route('admin.rubriques.site', [$site, 'enseignement']), false);
    $this->get(route('admin.catalogue.publier.voir', $site))->assertOk();

    // Préparation du cycle primaire via l'éditeur partagé (sans horaire fictif)
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.rubriques.enregistrer', [$site, 'enseignement']), [
            'cycles' => ['primaire'],
            'declared_on' => now('Africa/Brazzaville')->toDateString(),
        ])
        ->assertRedirect(route('admin.rubriques.site', [$site, 'enseignement']))
        ->assertSessionHas('status', 'C’est enregistré. Cela paraîtra avec le retour en ligne de la page.');

    $propEnseignement = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'enseignement')->firstOrFail();

    // Vérification anonyme avant geste 1 : rien en public
    auth()->logout();
    $this->get('/ecoles?q=Dolisie')->assertOk()->assertDontSeeText('École Primaire Synthétique Dolisie F01');
    $this->getJson('/carte/ecoles.geojson?q=Dolisie')->assertOk()->assertJsonPath('total', 0);

    // Geste 1 (D1) : préparer et enregistrer la version candidate
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.publier.preparer', $site), [
            'source_origin' => 'institutionnel',
            'source_label' => 'Répertoire fictif 2026',
            'source_reference' => 'REF-FICTIVE-DOL-01',
            'source_date' => '2026-12-01',
            'scope_note' => 'Page publique initiale sans contact ni GPS',
            'reason' => 'Première fiche utile pour Dolisie',
            'propositions' => [$propEnseignement->id],
        ])
        ->assertRedirect(route('admin.catalogue.publier.voir', $site));

    $candidat = CampusPublicationProposal::query()->where('campus_id', $site->id)->firstOrFail();
    expect($candidat->status)->toBe('preparee')
        ->and($site->fresh()->publication)->toBe(Publication::Brouillon);

    // Vérification anonyme après geste 1 : toujours absent
    auth()->logout();
    $this->get('/ecoles?q=Dolisie')->assertOk()->assertDontSeeText('École Primaire Synthétique Dolisie F01');

    // Un administrateur ordinaire ne peut pas valider sa propre préparation ni utiliser la voie D1
    $autreBrouillon = Campus::factory()->create(['city' => 'Dolisie', 'publication' => Publication::Brouillon, 'public_number' => null, 'public_slug' => null, 'landmark' => 'Face marché']);
    $candidatAdmin = app(PublierBrouillon::class)->preparer($adminOrdinaire, $autreBrouillon->id, [
        'source_origin' => 'fondateur',
        'source_label' => 'Note interne',
        'scope_note' => 'Test refus admin ordinaire',
        'reason' => 'Vérifier refus D1 pour administrateur ordinaire',
    ]);
    $this->actingAs($adminOrdinaire)->withSession(preuveDeSecondFacteur($adminOrdinaire))
        ->post(route('admin.catalogue.publier.decider', [$autreBrouillon, $candidatAdmin]), [
            'revision' => $candidatAdmin->revision,
            'confirmer' => '1',
            'mode_fondateur' => '1',
        ])
        ->assertForbidden();

    // Geste 2 (D1) : le fondateur confirme et publie la version exacte
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.publier.decider', [$site, $candidat]), [
            'revision' => $candidat->revision,
            'confirmer' => '1',
            'mode_fondateur' => '1',
        ])
        ->assertRedirect(route('admin.catalogue.index'));

    $site->refresh();
    expect($site->publication)->toBe(Publication::Publiee)
        ->and($site->public_number)->not->toBeNull()
        ->and($site->public_slug)->not->toBeNull()
        ->and($site->surveyed_at)->toBeNull()
        ->and($site->shifts)->toBe([])
        ->and($site->cycles()->actifs()->pluck('cycle')->all())->toBe(['primaire']);

    $numeroInitial = $site->public_number;
    $slugInitial = $site->public_slug;

    // Vérification anonyme : 1 résultat en liste, 0 épingle sur la carte, horsCarte = 1, pas de visite ni de confirmation
    auth()->logout();
    $this->get('/ecoles?q=Dolisie')
        ->assertOk()
        ->assertSeeText('École Primaire Synthétique Dolisie F01');
    $this->getJson('/carte/ecoles.geojson?q=Dolisie')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonCount(0, 'features')
        ->assertJsonCount(1, 'horsCarte');
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertSeeText('École Primaire Synthétique Dolisie F01')
        ->assertDontSeeText('Confirmée par la direction')->assertDontSeeText('Tenue par l’école')->assertDontSeeText('Vérifiée avec l’école')
        ->assertDontSeeText('Position relevée sur place')
        ->assertDontSeeText('REF-FICTIVE-DOL-01');

    // Ajout ultérieur d'une position issue d'une carte (2 gestes D1) : sans compte d'école, le fondateur relit et publie lui-même.
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('admin.rubriques.site', [$site, 'localisation']))->assertOk()->assertSeeText('Voir ce que ça donne')->assertDontSeeText('Envoyer en relecture');
    $retour = $this
        ->post(route('admin.rubriques.enregistrer', [$site, 'localisation']), [
            'city' => 'Dolisie',
            'district' => 'Centre-Ville',
            'landmark' => 'À 100 m de la poste',
            'latitude' => -4.1983,
            'longitude' => 12.6666,
            'position_source' => 'carte_en_ligne',
        ])
        ->assertSessionHas('status', 'Correction prête, pas encore en ligne. Vérifie-la, puis publie-la plus bas.');

    $propLoc = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'localisation')->latest('created_at')->firstOrFail();
    $retour->assertRedirect(route('admin.rubriques.site', [$site, 'localisation']).'#demande-'.$propLoc->id);
    expect($site->fresh()->latitude)->toBeNull(); // Rien de public avant geste 2

    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.rubriques.publier-fondateur', [$site, $propLoc]), [
            'revision' => $propLoc->revision,
            'motif' => 'Position repérée sur carte en ligne',
            'confirmer' => '1',
        ])
        ->assertRedirect();

    $site->refresh();
    expect($site->public_number)->toBe($numeroInitial)
        ->and($site->public_slug)->toBe($slugInitial)
        ->and($site->position_source)->toBe('carte_en_ligne')
        ->and($site->surveyed_at)->toBeNull();

    auth()->logout();
    $this->getJson('/carte/ecoles.geojson?q=Dolisie')
        ->assertOk()
        ->assertJsonCount(1, 'features');
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertSeeText('Position prise sur une carte en ligne')
        ->assertDontSeeText('Position relevée sur place')
        ->assertDontSeeText('Confirmée par la direction')->assertDontSeeText('Tenue par l’école')->assertDontSeeText('Vérifiée avec l’école');
});

it('F01.2 : sources multiples sur un même site, aucun droit implicite, refus des pièces privées et tarifs/numéros non autorisés', function () {
    $fondateur = creerFondateur();
    Role::Relais->preparer();
    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais);
    $visiteur = User::factory()->create();
    $declarant = User::factory()->create();

    $recevoir = app(RecevoirSignalement::class);
    $examiner = app(ExaminerSignalement::class);

    // 1. Relevé relais accepté (crée 1 site brouillon) + photo de travail privée + contact privé
    $releve = $recevoir->terrain($relais, $relais->id, [
        'id' => (string) Str::uuid(),
        'type' => 'releve',
        'prisLe' => now('Africa/Brazzaville')->toIso8601String(),
        'nomEnseigne' => 'Institut Multi-Sources Nkayi',
        'typeEcole' => 'privee',
        'niveaux' => ['primaire'],
        'repere' => 'Enseigne visible',
    ]);

    $photoPrivee = (new SchoolReportPhoto)->forceFill([
        'id' => (string) Str::uuid(),
        'school_report_id' => $releve->id,
        'role' => 'signboard',
        'path' => 'private/test-photo.webp',
        'mime' => 'image/webp',
        'size' => 1024,
        'width' => 800,
        'height' => 600,
        'taken_at' => now('Africa/Brazzaville')->toIso8601String(),
        'subjects' => ['enseigne'],
        'sha256' => str_repeat('a', 64),
    ]);
    $photoPrivee->save();
    (new SchoolReportContact)->forceFill([
        'id' => (string) Str::uuid(),
        'school_report_id' => $releve->id,
        'details' => [
            'role' => 'direction',
            'name' => 'Direction Privée Test',
            'phone' => '242061112233',
            'channel' => 'sur_place',
            'consent' => false,
        ],
    ])->save();

    $examiner->handle($fondateur, $releve->id, [
        'revision' => $releve->revision,
        'geste' => 'creer',
        'message' => 'Création brouillon depuis relevé',
        'compare' => true,
        'nom' => 'Institut Multi-Sources Nkayi',
        'type' => 'privee',
        'ville' => 'Nkayi',
        'quartier' => 'Mouana-Ntô',
    ], true);

    $site = Campus::query()->findOrFail($releve->fresh()->campus_id);
    expect($site->publication)->toBe(Publication::Publiee);
    $site->forceFill(['publication' => Publication::Brouillon])->save();
    // La base elle-même interdit un numéro public sans date d'accord (contrainte campuses_telephone_affichable)
    refuseParLaBase(fn () => $site->forceFill(['public_phone' => '242069998877', 'public_phone_agreed_on' => null])->save());
    $site->refresh();
    $site->forceFill(['landmark' => 'Avenue de la gare'])->save();

    // 2. Déclaration école rattachée au même site
    $declaration = $recevoir->formulaire($declarant, [
        'source' => 'direction',
        'envoi' => (string) Str::uuid(),
        'nom' => 'Institut Multi-Sources Nkayi',
        'type' => 'privee',
        'ville' => 'Nkayi',
        'precision' => 'Déclaration simple',
    ], false);
    $examiner->handle($fondateur, $declaration->id, [
        'revision' => $declaration->revision,
        'geste' => 'rattacher',
        'site' => $site->id,
        'message' => 'Rattaché au même site',
        'compare' => true,
    ], true);

    // 3. Signalement visiteur rattaché au même site
    $signalement = $recevoir->formulaire($visiteur, [
        'source' => 'particulier',
        'envoi' => (string) Str::uuid(),
        'nom' => 'Institut Multi-Sources Nkayi',
        'type' => 'privee',
        'ville' => 'Nkayi',
        'precision' => 'Signalé par un parent',
    ], false);
    $examiner->handle($fondateur, $signalement->id, [
        'revision' => $signalement->revision,
        'geste' => 'rattacher',
        'site' => $site->id,
        'message' => 'Rattaché au même site',
        'compare' => true,
    ], true);

    // Aucun droit implicite créé pour relais, déclarant ou visiteur
    expect(SchoolMembership::query()->where('institution_id', $site->institution_id)->count())->toBe(0)
        ->and(SchoolReport::query()->where('campus_id', $site->id)->count())->toBe(3);

    // Diagnostic et publication D1 : signale les éléments privés/inéligibles et ne les publie pas
    $publier = app(PublierBrouillon::class);
    $diag = $publier->diagnostiquer($site);
    expect($diag['ineligibles'])->not->toBeEmpty();

    $candidat = $publier->preparer($fondateur, $site->id, [
        'source_origin' => 'relais',
        'source_label' => 'Relevé + déclaration + signalement',
        'scope_note' => 'Page publique minimale sans pièce privée ni numéro non autorisé',
        'reason' => 'Publication multi-sources',
    ]);
    $publie = $publier->deciderEtPublier($fondateur, $candidat->id, $candidat->revision, true);

    expect($publie->public_phone)->toBeNull()
        ->and($publie->media()->count())->toBe(0)
        ->and($photoPrivee->fresh())->not->toBeNull();

    $this->get($publie->adressePublique().'/')
        ->assertOk()
        ->assertDontSeeText('242069998877')
        ->assertDontSeeText('242061112233')
        ->assertDontSeeText('Direction Privée Test');
});

it('F01.3 : idempotence, version remplacée, perte d’habilitation et prise de responsabilité par une école bloquent D1', function () {
    $fondateur = creerFondateur();
    $site = Campus::factory()->create([
        'city' => 'Pointe-Noire',
        'publication' => Publication::Publiee,
        'public_number' => 712345,
        'public_slug' => 'ecole-test-f013',
        'landmark' => 'Repère initial',
    ]);

    // Un simple compte utilisateur sans relation vérifiée ne bloque PAS D1
    User::factory()->create();

    $proposer = app(ProposerRubrique::class);
    $publier = app(PublierRubrique::class);

    // Geste 1 : correction documentée
    $prop1 = $proposer->enregistrer($fondateur, $site->id, 'localisation', null, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Repère corrigé v1',
    ]);
    $versionAvant = $site->page_version;

    // Geste 2 : décision + publication D1
    $publier->publierParFondateur($fondateur, $site->id, $prop1->id, $prop1->revision, 'Correction repère vérifié');

    // Rejeu idempotent du même geste 2 : ne republie pas une deuxième fois et garde numéro/slug/version
    $publier->publierParFondateur($fondateur, $site->id, $prop1->id, 1, 'Correction repère vérifié');

    $site->refresh();
    expect($site->page_version)->toBe($versionAvant + 1)
        ->and($site->public_number)->toBe(712345)
        ->and($site->public_slug)->toBe('ecole-test-f013')
        ->and(DB::table('publication_decisions')->where('campus_id', $site->id)->where('action', 'corriger_fondateur')->count())->toBe(1);

    // Essai sur version remplacée/obsolète (revision 99) -> refus lisible, rien ne paraît
    $prop2 = $proposer->enregistrer($fondateur, $site->id, 'localisation', null, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Repère v2',
    ]);
    expect(fn () => $publier->publierParFondateur($fondateur, $site->id, $prop2->id, 99, 'Mauvaise révision'))
        ->toThrow(ValidationException::class, 'déjà été traitée');
    expect($site->refresh()->landmark)->toBe('Repère corrigé v1');

    // Représentation ambiguë (demande ouverte) -> refus D1
    $demandeur = User::factory()->create();
    (new RepresentationRequest)->forceFill([
        'id' => (string) Str::uuid(),
        'user_id' => $demandeur->id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Directeur->value,
        'status' => 'envoyee',
        'revision' => 1,
        'dialogue' => [],
    ])->save();
    expect(fn () => $publier->publierParFondateur($fondateur, $site->id, $prop2->id, $prop2->revision, 'Tentative avec demande ouverte'))
        ->toThrow(ValidationException::class);

    RepresentationRequest::query()->where('campus_id', $site->id)->update(['status' => 'refusee', 'decided_by' => $fondateur->id, 'decided_at' => now()]);

    // Prise de responsabilité par une direction -> refus D1
    $directeur = User::factory()->create();
    $mandat = SchoolMembership::factory()->create([
        'user_id' => $directeur->id,
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Directeur,
    ]);
    expect(fn () => $publier->publierParFondateur($fondateur, $site->id, $prop2->id, $prop2->revision, 'Tentative avec direction active'))
        ->toThrow(ValidationException::class);

    // Proposition d'une école mandatée -> refus D1 strict (403)
    $propEcole = $proposer->enregistrer($directeur, $site->id, 'localisation', $mandat->id, [
        'city' => 'Pointe-Noire',
        'landmark' => 'Repère proposé par direction',
    ]);
    expect(fn () => $publier->publierParFondateur($fondateur, $site->id, $propEcole->id, $propEcole->revision, 'Tentative D1 sur proposition école'))
        ->toThrow(HttpException::class);

    // Perte d'habilitation fondateur -> refus 403
    $mandat->forceFill(['status' => StatutMandat::Retire, 'revoked_at' => now()])->save();
    $fondateur->removeRole(Role::Fondateur);
    expect(fn () => $publier->publierParFondateur($fondateur, $site->id, $prop2->id, $prop2->revision, 'Après perte du rôle fondateur'))
        ->toThrow(HttpException::class);
});

it('F01.4 : les deux entrées de l’éditeur commun distinguent l’acteur réel et n’ouvrent aucun mandat à l’agent NTanova', function () {
    $fondateur = creerFondateur();
    $directeur = User::factory()->create();
    $site = Campus::factory()->create([
        'city' => 'Brazzaville',
        'publication' => Publication::Publiee,
        'public_number' => 712399,
        'public_slug' => 'ecole-editeur-commun',
    ]);
    $mandat = SchoolMembership::factory()->create([
        'user_id' => $directeur->id,
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Directeur,
    ]);

    // Entrée NTanova : l’école est nommée et confirme, l’agent n’a aucun mandat, tracée dans assistance_page
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('admin.rubriques.ma-page', $site))
        ->assertOk()
        ->assertSeeText('Corriger la page · '.$site->institution->name)->assertSeeText('L’école confirme chaque correction');

    // L'agent NTanova ne reçoit aucun mandat et ne peut pas accéder à l'équipe ni émettre un accord scolaire
    expect(SchoolMembership::query()->where('user_id', $fondateur->id)->exists())->toBeFalse();
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('ecole.page.equipe.index', ['numero' => (string) $site->public_number]))
        ->assertNotFound();
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('ecole.page.accords.index', ['numero' => (string) $site->public_number, 'rubrique' => 'telephone']))
        ->assertNotFound();

    // La direction reprend l'entretien sur le même site sans recréer la page
    $this->actingAs($directeur)
        ->get(route('ecole.page.hub', ['numero' => (string) $site->public_number]))
        ->assertOk()
        ->assertSeeText($site->institution->name)
        ->assertDontSeeText('sous identité NTanova');
});

it('F01.5 (non-régression Test 5) : décocher l’unique rubrique pédagogique lors de la préparation de 1re publication fait échouer le minimum publiable', function () {
    $fondateur = creerFondateur();
    $site = Campus::factory()->brouillon()->create([
        'city' => 'Dolisie',
        'district' => 'Centre',
        'landmark' => null,
        'latitude' => null,
        'longitude' => null,
        'curriculum_note' => null,
        'shifts' => [],
    ]);

    // Unique rubrique pédagogique préparée sur ce brouillon : Primaire
    $propPrimaire = app(ProposerRubrique::class)->enregistrer($fondateur, $site->id, 'enseignement', null, [
        'cycles' => ['primaire'],
        'declared_on' => now('Africa/Brazzaville')->toDateString(),
    ]);

    // Soumission SANS cocher l'unique proposition Primaire -> refus obligatoire (minimum non atteint)
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.publier.preparer', $site), [
            'source_origin' => 'fondateur',
            'source_label' => 'Vérification fictive Dolisie',
            'scope_note' => 'Identité et localité',
            'reason' => 'Test sans rubrique cochée',
            // 'propositions' volontairement absent / décoché
        ])
        ->assertSessionHasErrors('minimum');

    expect(CampusPublicationProposal::query()->where('campus_id', $site->id)->count())->toBe(0);

    // En recochant la proposition Primaire -> préparation acceptée
    $this->post(route('admin.catalogue.publier.preparer', $site), [
        'source_origin' => 'fondateur',
        'source_label' => 'Vérification fictive Dolisie',
        'scope_note' => 'Identité, localité et cycle primaire',
        'reason' => 'Test avec rubrique Primaire cochée',
        'propositions' => [$propPrimaire->id],
    ])->assertRedirect(route('admin.catalogue.publier.voir', $site))->assertSessionHasNoErrors();

    expect(CampusPublicationProposal::query()->where('campus_id', $site->id)->where('status', 'preparee')->count())->toBe(1);
});

it('F01.6 : sélection partielle (0, 1 sur 2, toutes), conservation des cases en cas d’erreur, refus des propositions étrangères/obsolètes et récapitulatif exact du geste 2', function () {
    $fondateur = creerFondateur();
    $site = Campus::factory()->brouillon()->create([
        'city' => 'Dolisie',
        'district' => 'Centre',
        'landmark' => 'Près de la gare fictive',
        'latitude' => null,
        'longitude' => null,
        'curriculum_note' => null,
        'shifts' => [],
    ]);
    $autreSite = Campus::factory()->brouillon()->create(['city' => 'Nkayi', 'landmark' => 'Marché']);

    $proposer = app(ProposerRubrique::class);
    $propEnseignement = $proposer->enregistrer($fondateur, $site->id, 'enseignement', null, [
        'cycles' => ['primaire'],
        'declared_on' => now('Africa/Brazzaville')->toDateString(),
    ]);
    $propEquipements = $proposer->enregistrer($fondateur, $site->id, 'equipements', null, [
        'observed_on' => now('Africa/Brazzaville')->toDateString(),
        'equipements' => ['bibliotheque' => ['value' => 'present']],
    ]);
    $propEtrangere = $proposer->enregistrer($fondateur, $autreSite->id, 'enseignement', null, [
        'cycles' => ['college'],
        'declared_on' => now('Africa/Brazzaville')->toDateString(),
    ]);
    $propObsolete = $proposer->enregistrer($fondateur, $site->id, 'localisation', null, [
        'city' => 'Dolisie',
        'landmark' => 'Repère obsolète',
    ]);
    $propObsolete->forceFill(['status' => 'retiree'])->save();

    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur));

    // 1. Refus d'une proposition appartenant à un autre site
    $this->post(route('admin.catalogue.publier.preparer', $site), [
        'source_origin' => 'fondateur',
        'source_label' => 'Source Dolisie',
        'scope_note' => 'Test proposition étrangère',
        'reason' => 'Doit être refusée',
        'propositions_soumises' => '1',
        'propositions' => [$propEtrangere->id],
    ])->assertSessionHasErrors('propositions');

    // 2. Refus d'une proposition obsolète (retirée)
    $this->post(route('admin.catalogue.publier.preparer', $site), [
        'source_origin' => 'fondateur',
        'source_label' => 'Source Dolisie',
        'scope_note' => 'Test proposition obsolète',
        'reason' => 'Doit être refusée',
        'propositions_soumises' => '1',
        'propositions' => [$propObsolete->id],
    ])->assertSessionHasErrors('propositions');

    // 3. Sélection de 1 sur 2 : enseignement cochée, équipements décochée
    $this->post(route('admin.catalogue.publier.preparer', $site), [
        'source_origin' => 'fondateur',
        'source_label' => 'Répertoire Dolisie partiel',
        'scope_note' => 'Cycle primaire uniquement',
        'reason' => 'Préparation sélective 1 sur 2',
        'propositions_soumises' => '1',
        'propositions' => [$propEnseignement->id],
    ])->assertRedirect(route('admin.catalogue.publier.voir', $site))->assertSessionHasNoErrors();

    $candidat = CampusPublicationProposal::query()->where('campus_id', $site->id)->where('status', 'preparee')->sole();
    expect($candidat->snapshot['propositions'])->toHaveCount(1)
        ->and($candidat->snapshot['propositions'][0]['id'])->toBe($propEnseignement->id)
        ->and($candidat->snapshot['propositions_exclues'])->toHaveCount(1)
        ->and($candidat->snapshot['propositions_exclues'][0]['id'])->toBe($propEquipements->id);

    // Avant de publier, l'écran donne ce que dira la page : la rubrique retenue y est, l'autre est nommée à part.
    $aPublier = HTMLDocument::createFromString($this->get(route('admin.catalogue.publier.voir', $site))->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('#publier');
    expect($aPublier->querySelector('dl')->textContent)->toContain('Primaire', 'Près de la gare fictive')->not->toContain('Bibliothèque')
        ->and($aPublier->textContent)->toContain('Laissé de côté', 'Équipements');

    // 4. Décision et publication : seule la rubrique retenue est publiée, la rubrique décochée reste en attente
    $this->post(route('admin.catalogue.publier.decider', [$site, $candidat]), [
        'revision' => $candidat->revision,
        'confirmer' => '1',
        'mode_fondateur' => '1',
    ])->assertRedirect(route('admin.catalogue.index'));

    $site->refresh();
    expect($site->cycles()->actifs()->pluck('cycle')->all())->toBe(['primaire'])
        ->and($propEnseignement->fresh()->status)->toBe('diffusee')
        ->and($propEquipements->fresh()->status)->toBe('envoyee');

    // Page publique anonyme : Primaire présent, Bibliothèque absente
    auth()->logout();
    $this->get($site->adressePublique().'/')
        ->assertOk()
        ->assertSeeText('Primaire')
        ->assertDontSeeText('Bibliothèque');
});

it('F01.7 : modification d’une rubrique retenue ou apparition d’un mandat entre geste 1 et geste 2 bloque la publication', function () {
    $fondateur = creerFondateur();
    $site = Campus::factory()->brouillon()->create([
        'city' => 'Dolisie',
        'landmark' => null,
        'shifts' => [],
    ]);
    $prop = app(ProposerRubrique::class)->enregistrer($fondateur, $site->id, 'enseignement', null, [
        'cycles' => ['primaire'],
        'declared_on' => now('Africa/Brazzaville')->toDateString(),
    ]);

    $publier = app(PublierBrouillon::class);
    $candidat = $publier->preparer($fondateur, $site->id, [
        'source_origin' => 'fondateur',
        'source_label' => 'Source test',
        'scope_note' => 'Périmètre minimal',
        'reason' => 'Vérifier garde entre gestes 1 et 2',
        'propositions' => [$prop->id],
    ]);

    // La révision de la rubrique retenue évolue entre geste 1 et geste 2 : rien ne paraît, une phrase le dit et ramène à l'écran
    $prop->forceFill(['revision' => $prop->revision + 1])->save();
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.publier.decider', [$site, $candidat]), [
            'revision' => $candidat->revision,
            'confirmer' => '1',
            'mode_fondateur' => '1',
        ])->assertRedirect(route('admin.catalogue.publier.voir', $site))
        ->assertSessionHasErrors(['demande' => PublierBrouillon::CHANGEE]);
    expect($site->refresh()->publication)->toBe(Publication::Brouillon);

    // L'écran le dit avant : cette préparation est dépassée, on en refait une.
    $this->get(route('admin.catalogue.publier.voir', $site))->assertOk()->assertDontSee('id="publier"', false)->assertSee('id="preparer"', false)->assertSeeText('a changé depuis');

    // Remise en phase puis apparition d'une demande de représentation -> refus D1
    $prop->forceFill(['revision' => 1])->save();
    (new RepresentationRequest)->forceFill([
        'id' => (string) Str::uuid(),
        'user_id' => User::factory()->create()->id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Directeur->value,
        'status' => 'envoyee',
        'revision' => 1,
        'dialogue' => [],
    ])->save();

    $this->post(route('admin.catalogue.publier.decider', [$site, $candidat]), [
        'revision' => $candidat->revision,
        'confirmer' => '1',
        'mode_fondateur' => '1',
    ])->assertRedirect(route('admin.catalogue.publier.voir', $site))
        ->assertSessionHasErrors('representation');
});
