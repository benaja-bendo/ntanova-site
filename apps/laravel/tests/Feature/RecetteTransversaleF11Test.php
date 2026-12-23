<?php

use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Relais\GererPaieRelais;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\CanalVerification;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusPublicationProposal;
use App\Models\PublicationAgreement;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\SchoolEnquiry;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('F11.1 : saisie documentée sans compte -> brouillon -> 1re publication D1 sans GPS -> recherche -> ajout GPS sourcé -> carte -> retrait', function () {
    $this->seed(RoleSeeder::class);
    $fondateur = User::factory()->withTwoFactor()->create();
    $fondateur->assignRole(Role::Fondateur->value);

    // 1. Saisie documentée en brouillon sans GPS ni compte école
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->post(route('admin.catalogue.creer'), [
            'nom' => 'Collège Transversal F111',
            'type' => 'privee',
            'ville' => 'Sibiti',
            'quartier' => 'Centre',
            'source_origin' => 'institutionnel',
            'source_label' => 'Répertoire fictif F11',
            'source_reference' => 'F11-SIB-01',
            'source_date' => now('Africa/Brazzaville')->toDateString(),
            'compare' => '1',
        ])->assertRedirect(route('admin.catalogue.index'));

    $site = Campus::query()->whereHas('institution', fn ($q) => $q->where('name', 'Collège Transversal F111'))->sole();
    expect($site->publication)->toBe(Publication::Brouillon)->and($site->public_number)->toBeNull();

    // Ajout d'un cycle sur le brouillon
    CampusCycle::factory()->for($site)->create(['cycle' => 'college']);

    // 2. Première publication en 2 gestes distincts D1 (préparer puis décider/publier)
    $pub = app(PublierBrouillon::class);
    $prop = $pub->preparer($fondateur, $site->id, [
        'source_origin' => 'institutionnel',
        'source_label' => 'Répertoire fictif F11',
        'source_date' => now('Africa/Brazzaville')->toDateString(),
        'scope_note' => 'Identité, ville, quartier et cycle collège vérifiés',
        'reason' => 'Vérification documentaire complète',
    ]);
    $site = $pub->deciderEtPublier($fondateur, $prop->id, $prop->revision, true);
    expect($site->publication)->toBe(Publication::Publiee)->and($site->public_number)->not->toBeNull();

    // 3. Recherche anonyme sans GPS : visible dans la liste et dans horsCarte, 0 point GPS
    $this->get('/ecoles/?ville=Sibiti')->assertOk()->assertHeaderMissing('Set-Cookie')->assertSeeText('Collège Transversal F111');
    $geoAvant = $this->get('/carte/ecoles.geojson?ville=Sibiti')->assertOk();
    expect($geoAvant->json('features'))->toHaveCount(0)->and($geoAvant->json('horsCarte'))->toHaveCount(1);

    // 4. Ajout d'une position sourcée (carte_en_ligne) via D1 en 2 gestes -> apparaît sur la carte avec mention approximative
    $propLoc = app(ProposerRubrique::class)->enregistrer($fondateur, $site->id, 'localisation', null, [
        'city' => 'Sibiti',
        'district' => 'Centre',
        'latitude' => '-3.6819',
        'longitude' => '13.3499',
        'position_source' => 'carte_en_ligne',
        'origin' => 'carte_en_ligne',
        'date' => now('Africa/Brazzaville')->toDateString(),
    ]);
    app(PublierRubrique::class)->publierParFondateur($fondateur, $site->id, $propLoc->id, $propLoc->revision, 'Position sourcée vérifiée');

    $geoApres = $this->get('/carte/ecoles.geojson?ville=Sibiti')->assertOk();
    expect($geoApres->json('features'))->toHaveCount(1)
        ->and($geoApres->json('features.0.properties.approximatif'))->toBeTrue();

    // 5. Retrait volontaire -> adresse publique 404 mais dossier privé conservé
    $urlPublique = $site->adressePublique().'/';
    $site->update(['publication' => Publication::Retiree, 'retired_at' => now()]);
    $this->get($urlPublique)->assertNotFound();
    $this->actingAs($fondateur)->withSession(preuveDeSecondFacteur($fondateur))
        ->get(route('admin.catalogue.site', $site))->assertOk()->assertSeeText('Répertoire fictif F11');
});

it('F11.2 : invitation direction -> délégation -> proposition -> précision -> publication -> constat anonyme indépendant + révocation en cours', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    $site = Campus::factory()->publiee()->create(['public_number' => 799201, 'public_slug' => 'ecole-f112', 'city' => 'Dolisie', 'page_version' => 1]);
    $admin = agentInterne('administrateur');
    $relecteur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    // Invitation direction créée via InviterDansUneEcole puis acceptée
    $directeurUser = User::factory()->create(['email' => 'dir-f112@example.test']);
    $inv = app(InviterDansUneEcole::class)->handle(
        $admin,
        $directeurUser->email,
        RoleEcole::Directeur,
        $site->institution,
        null,
        CanalVerification::Appel,
        now('Africa/Brazzaville')->toDateString(),
        'Appel indépendant vérifié',
        administration: true,
    );
    $this->actingAs($directeurUser)->post(route('mon-compte.invitations.accepter', $inv))->assertRedirect()->assertSessionHasNoErrors();
    $dirMandat = SchoolMembership::query()->where('user_id', $directeurUser->id)->sole();

    // Délégation au secrétariat pour Ma page
    $fonction = SchoolFunction::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'name' => 'Secrétariat F112',
        'permissions' => [PermissionEcole::ConsulterPage->value, PermissionEcole::ProposerSite->value],
    ]);
    $secretaire = SchoolMembership::factory()->create([
        'institution_id' => $site->institution_id,
        'campus_id' => $site->id,
        'role' => RoleEcole::Personnel,
        'school_function_id' => $fonction->id,
    ]);

    // Proposition -> Précision -> Réponse -> Approbation -> Publication -> Constat indépendant
    $prop = app(ProposerRubrique::class)->enregistrer($secretaire->user, $site->id, 'localisation', $secretaire->id, [
        'city' => 'Dolisie',
        'landmark' => 'En face du rond-point central',
    ]);
    app(SuivreRubrique::class)->agir($relecteur, $site->id, $prop->id, null, ['geste' => 'preciser', 'revision' => 1, 'message' => 'Confirmez le quartier.']);
    app(SuivreRubrique::class)->agir($secretaire->user, $site->id, $prop->id, $secretaire->id, ['geste' => 'repondre', 'revision' => 2, 'message' => 'Quartier Centre.', 'confirmation' => '1']);
    app(SuivreRubrique::class)->agir($relecteur, $site->id, $prop->id, null, ['geste' => 'approuver', 'revision' => 3]);
    app(PublierRubrique::class)->handle($publieur, $site->id, $prop->id, 4);

    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
    Http::fake([$url => Http::response('<main><article data-fiche="799201" data-version-page="2">Dolisie · En face du rond-point central</article></main>', 200)]);
    config(['app.url' => 'http://127.0.0.1:8000']);
    expect(app(ConstaterRubrique::class)->handle($prop->fresh()))->toBeTrue();
    expect($prop->fresh()->status)->toBe('constatee');

    // Révocation du secrétariat en cours -> nouvelle saisie immédiatement bloquée
    $secretaire->forceFill(['status' => 'retire', 'revoked_at' => now()])->save();
    $this->actingAs($secretaire->user)->post(route('ecole.page.rubrique.enregistrer', [$site->public_number, 'localisation-et-repere']), [
        'city' => 'Dolisie', 'landmark' => 'Tentative après révocation',
    ])->assertNotFound();
    expect($dirMandat->fresh()->revoked_at)->toBeNull();
});

it('F11.3 : partage Conversation -> question précise -> réponse -> retrait du groupe + retrait urgent téléphone (D3)', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create([
        'public_number' => 799301,
        'public_slug' => 'langues-f113',
        'public_phone' => '242067778899',
        'public_phone_agreed_on' => now('Africa/Brazzaville')->toDateString(),
        'signboard_phone' => '242067778899',
    ]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    $prog = CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation',
        'title' => 'Anglais',
        'public_code' => 'anglais',
        'sessions' => [[
            'code' => 'conversation',
            'title' => 'Conversation',
            'slots' => [['day' => 2, 'start' => '18:30', 'end' => '20:00']],
            'full' => false,
        ]],
    ]);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    // Question précise sur Conversation
    $html = $this->actingAs($visiteur)
        ->get(route('dialogue.ecrire', [$site->public_number, 'formation' => 'anglais', 'groupe' => 'conversation']))
        ->assertOk()->assertSeeText('Anglais · Conversation')->getContent();
    $envoi = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('input[name="envoi"]')->getAttribute('value');
    $this->post(route('dialogue.envoyer', $site->public_number), [
        'envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Nouvelle rentrée ?', 'accord' => '1',
    ])->assertRedirect();
    $msg = SchoolEnquiry::sole();

    // Réponse puis retrait du groupe -> alerte au retour
    $this->actingAs($directeur->user)->post(route('ecole.page.questions.repondre', [$site->public_number, $msg]), ['reponse' => 'En janvier.'])->assertRedirect();
    $prog->update(['sessions' => []]);
    $this->actingAs($visiteur)->get(route('dialogue.lire', $msg))->assertOk()->assertSeeText('n’est plus affiché sur la page actuelle');

    // Retrait urgent téléphone : masque à la fois public_phone et signboard_phone identique (D3)
    $this->actingAs($directeur->user)->post(route('ecole.page.retrait-urgent', $site->public_number), [
        'rubrique' => 'telephone',
        'cible' => '242067778899',
        'motif' => 'Numéro réattribué',
    ])->assertRedirect();

    $this->get($site->adressePublique().'/')->assertOk()->assertDontSee('06 777 88 99')->assertDontSee('242067778899');
});

it('F11.4 : collecte relais spontanée, téléphone partagé cloisonné, suspension et reprise idempotente', function () {
    $this->seed(RoleSeeder::class);
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();

    $relais1 = User::factory()->create();
    $relais1->assignRole(Role::Relais->value);
    $relais2 = User::factory()->create();
    $relais2->assignRole(Role::Relais->value);

    $fiche = [
        'id' => (string) Str::uuid(), 'lotId' => null, 'type' => 'releve',
        'prisLe' => now()->toISOString(), 'nomEnseigne' => 'École F114',
        'typeEcole' => 'privee', 'niveaux' => ['primaire'],
        'position' => null, 'precisionM' => null, 'direction' => 'absente',
    ];

    // Envoi initial
    $this->actingAs($relais1)->withHeader('X-Relais-Auteur', $relais1->id)
        ->postJson('/api/v1/releves', $fiche)->assertCreated()->assertJsonPath('reponse', 'recu');

    // Autre compte sur le même téléphone ne voit rien de relais1
    $this->actingAs($relais2)->withHeader('X-Relais-Auteur', $relais2->id)
        ->getJson('/api/v1/moi/releves')->assertExactJson([]);

    // Suspension bloque tout envoi
    $relais1->removeRole(Role::Relais->value);
    $this->actingAs($relais1)->withHeader('X-Relais-Auteur', $relais1->id)
        ->postJson('/api/v1/releves', $fiche)->assertForbidden();

    // Rétablissement -> rejeu idempotent sans doublon
    $relais1->assignRole(Role::Relais->value);
    $this->actingAs($relais1)->withHeader('X-Relais-Auteur', $relais1->id)
        ->postJson('/api/v1/releves', $fiche)->assertOk()->assertJsonPath('reponse', 'deja_recu');
});

it('F11.6 : non-réapparition après rejeu de tâches, anciens constats, accords expirés ou droits révoqués', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    Storage::fake('local');

    $fondateur = agentInterne('fondateur');
    $decideur = agentInterne('decideur');
    $publieur = agentInterne('publication');

    $site = Campus::factory()->publiee()->create([
        'public_number' => 799601,
        'public_slug' => 'ecole-non-reapparition-f116',
        'city' => 'Pointe-Noire',
        'public_phone' => '242068889900',
        'public_phone_agreed_on' => now('Africa/Brazzaville')->toDateString(),
        'signboard_phone' => '242068889900',
        'page_version' => 2,
    ]);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();

    // 1. Photo publique retirée + accord expiré + retrait urgent du téléphone
    Storage::disk('local')->put('public-media/f116-apercu.webp', 'webp-fictif');
    $media = CampusMedia::factory()->for($site)->create([
        'public_code' => 'f116photo',
        'storage_path' => 'public-media/f116-apercu.webp',
        'retired_at' => now(),
    ]);

    $accordExpire = PublicationAgreement::factory()->for($site)->create([
        'membership_id' => $directeur->id,
        'author_id' => $directeur->user_id,
        'section' => RubriquePublique::Telephone,
        'status' => 'constate',
        'verified_by' => $decideur->id,
        'verified_at' => now()->subDays(2),
        'published_by' => $publieur->id,
        'published_at' => now()->subDays(2),
        'observed_at' => now()->subDays(2),
        'payload' => ['numero' => '242068889900', 'fin' => now('Africa/Brazzaville')->subDay()->toDateString()],
    ]);

    // Retrait urgent téléphone
    $this->actingAs($directeur->user)->post(route('ecole.page.retrait-urgent', $site->public_number), [
        'rubrique' => 'telephone',
        'cible' => '242068889900',
        'motif' => 'Retrait définitif F11.6',
    ])->assertRedirect();

    // Proposition de première publication antérieure + proposition de rubrique antérieure
    $anciennePub = new CampusPublicationProposal;
    $anciennePub->forceFill([
        'campus_id' => $site->id,
        'institution_id' => $site->institution_id,
        'base_version' => 1,
        'revision' => 2,
        'status' => 'publiee',
        'founder_exception' => true,
        'author_id' => $fondateur->id,
        'decided_by' => $fondateur->id,
        'decided_at' => now()->subHour(),
        'published_by' => $fondateur->id,
        'published_at' => now()->subHour(),
        'source_origin' => 'fondateur',
        'source_label' => 'Ancienne copie',
        'scope_note' => 'Ancien périmètre',
        'reason' => 'Test non-réapparition',
        'snapshot' => ['nom_etablissement' => $site->institution->name, 'ville_candidate' => 'Pointe-Noire'],
    ])->save();

    // Retrait volontaire de la page complète
    app(ChangerPublication::class)->handle($publieur, $site->id, $site->fresh()->page_version, 'Retrait complet F11.6', true);

    // 2. Rejouer pages:constater, ConstaterPublicationBrouillon, accord expiré -> RIEN ne réapparaît !
    $url = 'http://127.0.0.1:8000'.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
    Http::fake([$url => Http::response('<main><article data-fiche="799601" data-version-page="2">Ancien cache</article></main>', 200)]);

    config(['app.url' => 'http://127.0.0.1:8000']);
    expect(app(ConstaterPublicationBrouillon::class)->handle($anciennePub->fresh()))->toBeFalse();
    Artisan::call('pages:constater');
    Http::assertNothingSent();
    expect($anciennePub->fresh()->status)->toBe('remplacee');

    $site->refresh();
    expect($site->publication)->toBe(Publication::Retiree)
        ->and($site->public_phone)->toBeNull()
        ->and($site->signboard_phone)->toBeNull()
        ->and($accordExpire->fresh()->expire())->toBeTrue();

    // Page publique et photo retirée restent strictement 404
    auth()->logout();
    $this->get($site->adressePublique().'/')->assertNotFound();
    $this->get(route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']))->assertNotFound();

    // 3. Droit révoqué (mandat école + rôle interne) : aucun rejeu n'autorise une écriture
    $directeur->forceFill(['status' => 'retire', 'revoked_at' => now()])->save();
    $this->actingAs($directeur->user)->get(route('ecole.page.hub', $site->public_number))->assertNotFound();

    $decideur->removeRole(Role::Decideur->value);
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->get(route('admin'))->assertForbidden();

    // 4. Vérifier que les paiements/gains fictifs annulés ne réapparaissent pas dans les soldes actifs
    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais->value);
    $paie = app(GererPaieRelais::class);
    $jour = now('Africa/Brazzaville')->toDateString();
    $credit = $paie->ajouterGain($fondateur, ['relay_id' => $relais->id, 'amount_xaf' => 1500, 'earned_on' => $jour, 'reason' => 'Mission F11.6']);
    $transfert = $paie->enregistrerVersement($fondateur, ['relay_id' => $relais->id, 'amount_xaf' => 500, 'paid_on' => $jour]);
    $paie->annulerVersement($fondateur, $transfert->id, 'Annulation test');

    expect((int) RelayPayoutCredit::query()->actifs()->where('relay_id', $relais->id)->sum('amount_xaf'))->toBe(1500)
        ->and((int) RelayPayoutTransfer::query()->actifs()->where('relay_id', $relais->id)->sum('amount_xaf'))->toBe(0);
});
