<?php

use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Storage::fake('local');
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();
    $this->auteur = User::factory()->create();
    $this->auteur->assignRole('relais');
    $this->fiche = [
        'id' => (string) Str::uuid(), 'type' => 'releve', 'prisLe' => now()->toISOString(), 'nomEnseigne' => 'Institut témoin',
        'typeEcole' => 'publique', 'niveaux' => ['primaire'], 'position' => ['latitude' => -4.9, 'longitude' => 12.0],
        'precisionM' => 5, 'direction' => 'vue',
    ];
    $this->actingAs($this->auteur)->withHeader('X-Relais-Auteur', $this->auteur->id);
});

test('la collecte est personnelle, soumise à examen et indépendante du catalogue', function () {
    $this->getJson('/api/v1/moi')->assertOk()->assertJsonPath('id', $this->auteur->id);
    $this->postJson('/api/v1/releves', $this->fiche)->assertCreated()->assertJsonPath('reponse', 'recu');
    $this->postJson('/api/v1/releves', array_reverse($this->fiche, true))->assertOk()->assertJsonPath('reponse', 'deja_recu');
    $this->postJson('/api/v1/releves', ['precisionM' => 55] + $this->fiche)->assertConflict();
    expect(SchoolReport::sole()->status)->toBe('soumis')->and(Campus::count())->toBe(0)->and(Institution::count())->toBe(0);
    $this->getJson('/api/v1/moi/releves')->assertJsonPath('0.statut', 'a_valider')->assertJsonPath('0.position.latitude', -4.9);
    $autre = User::factory()->create();
    $autre->assignRole('relais');
    $this->actingAs($autre)->postJson('/api/v1/releves', $this->fiche)->assertUnauthorized();
    $this->withHeader('X-Relais-Auteur', $autre->id)->getJson('/api/v1/moi/releves')->assertExactJson([]);
    $this->postJson('/api/v1/releves', $this->fiche)->assertConflict();
    $this->assertDatabaseCount('school_reports', 1);
});

test('le contact chiffré est confirmé sans remonter dans le suivi', function () {
    $this->postJson('/api/v1/releves', $this->fiche)->assertCreated();
    $contact = ['releveId' => $this->fiche['id'], 'fonction' => 'directeur', 'nom' => 'Contact imaginaire', 'whatsapp' => '242060000000', 'accord' => true, 'accordLe' => now()->toISOString()];
    $this->postJson('/api/v1/contacts', ['accord' => false] + $contact)->assertUnprocessable();
    $this->postJson('/api/v1/contacts', $contact)->assertCreated();
    $this->postJson('/api/v1/contacts', $contact)->assertOk()->assertJsonPath('reponse', 'deja_recu');
    $this->postJson('/api/v1/contacts', array_reverse($contact, true))->assertOk()->assertJsonPath('reponse', 'deja_recu');
    $this->postJson('/api/v1/contacts', ['nom' => 'Autre nom'] + $contact)->assertConflict();
    $this->assertDatabaseCount('school_report_contacts', 1);
    expect(DB::table('school_report_contacts')->sole()->details)->not->toContain('Contact imaginaire');
    $this->getJson('/api/v1/moi/releves')->assertJsonPath('0.aContact', true)->assertDontSee('242060000000')->assertDontSee('Contact imaginaire');
    $url = route('admin.signalements.examiner', SchoolReport::sole());
    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))->get($url)->assertOk()->assertDontSee('242060000000')->assertDontSee('Contact imaginaire');
    $admin = agentInterne();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get($url)->assertOk()->assertSee('242060000000')->assertSee('Contact imaginaire');
    $autre = User::factory()->create();
    $autre->assignRole('relais');
    $this->actingAs($autre)->withHeader('X-Relais-Auteur', $autre->id)->postJson('/api/v1/contacts', $contact)->assertNotFound();
});

test('les photos privées sont relues par leur auteur et le décideur habilité uniquement', function () {
    $this->postJson('/api/v1/releves', $this->fiche)->assertCreated();
    $id = (string) Str::uuid();
    $chemin = '/api/v1/photos/'.$this->fiche['id'].'/'.$id;
    $image = imagecreatetruecolor(20, 12);
    ob_start();
    imagewebp($image);
    $octets = ob_get_clean();
    $deposer = fn ($contenu, $role = 'signboard') => $this->call('PUT', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'image/webp', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RELAIS_AUTEUR' => $this->auteur->id,
        'HTTP_X_PHOTO_ROLE' => $role, 'HTTP_X_PHOTO_PRIS_LE' => $this->fiche['prisLe'], 'HTTP_X_PHOTO_LARGEUR' => '20', 'HTTP_X_PHOTO_HAUTEUR' => '12',
    ], $contenu);
    $deposer('faux')->assertUnprocessable();
    $deposer($octets)->assertCreated();
    $deposer($octets)->assertOk()->assertJsonPath('reponse', 'deja_recu');
    $deposer($octets, 'building')->assertConflict();
    $photo = SchoolReportPhoto::sole();
    Storage::disk('local')->assertExists($photo->path);
    expect($photo->sha256)->toBe(hash('sha256', $octets));
    $liste = '/api/v1/moi/releves/'.$this->fiche['id'].'/photos';
    $url = $this->getJson($liste)->assertOk()->assertDontSee($photo->path)->json('0.url');
    $this->get($url)->assertOk()->assertContent($octets)->assertHeader('Content-Type', 'image/webp');
    $autre = User::factory()->create();
    $autre->assignRole('relais');
    $this->actingAs($autre)->withHeader('X-Relais-Auteur', $autre->id)->get($url)->assertNotFound();
    $this->getJson($liste)->assertNotFound();
    $this->auteur->removeRole('relais');
    $this->actingAs($this->auteur)->get($url)->assertForbidden();
    $admin = agentInterne('decideur');
    $interne = route('admin.signalements.photo', [SchoolReport::sole(), $photo]);
    $this->actingAs($admin)->get($interne)->assertRedirect(route('login'));
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get($interne)->assertOk()->assertContent($octets);
    $tiers = agentInterne('assistance');
    $this->actingAs($tiers)->withSession(preuveDeSecondFacteur($tiers))->get($interne)->assertForbidden();
});

test('un relais suspendu ou un dossier sans auteur ne peut rien envoyer', function () {
    $this->withHeader('X-Relais-Auteur', '')->postJson('/api/v1/releves', $this->fiche)->assertUnauthorized();
    $this->auteur->removeRole('relais');
    $this->withHeader('X-Relais-Auteur', $this->auteur->id)->postJson('/api/v1/releves', $this->fiche)->assertForbidden();
    $this->getJson('/api/v1/moi/lieux-connus')->assertForbidden();
    $this->assertDatabaseCount('school_reports', 0);
});

test('une position indisponible et un niveau non relevé restent explicites sans créer de fausse mesure', function () {
    $this->postJson('/api/v1/releves', ['position' => null, 'precisionM' => null, 'niveaux' => []] + $this->fiche)->assertCreated();
    $this->getJson('/api/v1/moi/releves')->assertJsonPath('0.position', null)->assertJsonPath('0.niveaux', []);
    $this->postJson('/api/v1/releves', ['position' => ['latitude' => -4.9]] + $this->fiche)->assertUnprocessable();
    $this->postJson('/api/v1/releves', ['position' => null, 'precisionM' => 8] + $this->fiche)->assertUnprocessable();
});
test('le relais peut remettre le contact après une absence mais pas après un refus', function () {
    foreach (['absente' => 201, 'refus' => 422] as $rencontre => $statut) {
        $id = (string) Str::uuid();
        $this->postJson('/api/v1/releves', ['id' => $id, 'direction' => $rencontre] + $this->fiche)->assertCreated();
        $this->postJson('/api/v1/contacts', ['releveId' => $id, 'fonction' => 'promoteur', 'accord' => true, 'accordLe' => now()->toISOString(), 'whatsapp' => '242061234562'])->assertStatus($statut);
    }
    $this->assertDatabaseCount('school_report_contacts', 1);
    $this->getJson('/api/v1/moi/releves')->assertDontSee('242061234562');
});

test('la synchronisation de la collecte ne consomme pas la limite du compte ou de l’école', function () {
    Route::middleware(['web', 'auth', 'throttle:2,1'])->get('/autre-espace-temoin', fn () => response()->noContent());
    $this->getJson('/api/v1/moi')->assertOk();
    $this->getJson('/api/v1/moi/releves')->assertOk();
    $this->get('/autre-espace-temoin')->assertNoContent();
    $this->get('/autre-espace-temoin')->assertNoContent();
    $this->get('/autre-espace-temoin')->assertTooManyRequests();
});

test('la correction d’un relevé repris de l’ancienne base est reçue pour son seul auteur', function () {
    $ancien = (string) Str::uuid();
    DB::table('field_submissions')->insert([
        'id' => $ancien, 'relay_id' => $this->auteur->id, 'origin' => 'import', 'sign_name' => 'Enseigne reprise', 'status' => 'a_corriger',
        'taken_at' => now()->subMonth(), 'received_at' => now()->subMonth(), 'payload' => '{}',
    ]);
    $correction = ['type' => 'correction', 'corrigeReleveId' => $ancien] + $this->fiche;
    $autre = User::factory()->create();
    $autre->assignRole('relais');
    $this->actingAs($autre)->withHeader('X-Relais-Auteur', $autre->id)->postJson('/api/v1/releves', $correction)->assertNotFound();
    $this->actingAs($this->auteur)->withHeader('X-Relais-Auteur', $this->auteur->id)->postJson('/api/v1/releves', $correction)->assertCreated();
    expect(SchoolReport::sole()->evidence['corrigeReleveId'])->toBe($ancien)
        ->and(DB::table('field_submissions')->value('status'))->toBe('a_corriger');
    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->get(route('admin.signalements.examiner', SchoolReport::sole()))->assertOk()->assertSee('Enseigne reprise');
});

test('la correction et son relevé initial sont consultables ensemble sans accepter l’école', function () {
    $this->postJson('/api/v1/releves', $this->fiche)->assertCreated();
    $initial = SchoolReport::sole();
    $correction = ['id' => (string) Str::uuid(), 'type' => 'correction', 'corrigeReleveId' => $this->fiche['id'], 'nomEnseigne' => 'Enseigne précisée'] + $this->fiche;
    $this->postJson('/api/v1/releves', $correction)->assertCreated();
    $nouveau = SchoolReport::where('request_id', $correction['id'])->sole();
    $agent = agentInterne('decideur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->get(route('admin.signalements.examiner', $nouveau))->assertOk()
        ->assertSee(route('admin.signalements.examiner', $initial))->assertSee('Institut témoin');
    $this->assertDatabaseCount('campuses', 0);
});
