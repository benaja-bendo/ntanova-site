<?php

use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();
    $this->relais = User::factory()->create();
    $this->relais->assignRole('relais');
    $this->actingAs($this->relais)->withHeader('X-Relais-Auteur', $this->relais->id);
});

/** @param array<string,mixed> $champs */
function ecoleVueDeLaRue(string $nom, array $champs = []): Campus
{
    static $numero = 797000;
    $numero++;

    return Campus::factory()->publiee()->for(Institution::factory()->state(['name' => $nom, 'kind' => 'privee']))->create($champs + [
        'city' => 'Pointe-Noire', 'neighbourhood' => 'Quartier test', 'landmark' => 'Près du marché', 'latitude' => -4.79, 'longitude' => 11.9,
        'public_number' => $numero, 'public_slug' => 'ecole-'.$numero,
    ]);
}

/** @return list<string> */
function nomsPresDuRelais(): array
{
    return collect(test()->getJson('/api/v1/moi/ecoles-a-completer')->assertOk()->json())->pluck('nom')->sort()->values()->all();
}

test('le relais lit ce qui manque, avec les seuls mots de la page publique', function () {
    $sansPhoto = ecoleVueDeLaRue('Sans photo', ['signboard_phone' => '242060000001', 'public_phone' => '242060000002', 'public_phone_agreed_on' => '2026-12-01']);
    CampusCycle::factory()->create(['campus_id' => $sansPhoto->id, 'cycle' => 'primaire']);
    CampusMedia::factory()->create(['campus_id' => ecoleVueDeLaRue('Sans repère', ['landmark' => ' '])->id]);
    CampusMedia::factory()->create(['campus_id' => ecoleVueDeLaRue('Sans position', ['latitude' => null, 'longitude' => null])->id, 'kind' => 'signboard']);
    CampusMedia::factory()->create(['campus_id' => ecoleVueDeLaRue('Complète')->id]);

    $lu = $this->getJson('/api/v1/moi/ecoles-a-completer')->assertOk()->assertDontSee('24206');
    expect(collect($lu->json())->pluck('manque', 'nom')->all())->toBe([
        'Sans photo' => ['photo'], 'Sans repère' => ['repere'], 'Sans position' => ['position'],
    ])->and($lu->json('0'))->toBe([
        'id' => $sansPhoto->id, 'nom' => 'Sans photo', 'etiquette' => null, 'ville' => 'Pointe-Noire', 'quartier' => 'Quartier test',
        'typeEcole' => 'privee', 'niveaux' => ['primaire'], 'repere' => 'Près du marché',
        'position' => ['latitude' => -4.79, 'longitude' => 11.9], 'manque' => ['photo'],
    ])->and($lu->json('2.position'))->toBeNull();
});

test('ni une page hors ligne, ni une école en désaccord, ni une école qui a un compte', function () {
    ecoleVueDeLaRue('Proposée');
    ecoleVueDeLaRue('Brouillon', ['publication' => Publication::Brouillon]);
    ecoleVueDeLaRue('Retirée', ['publication' => Publication::Retiree, 'retired_at' => now()]);
    ecoleVueDeLaRue('Fermée', ['private_status' => 'suspendu']);
    ecoleVueDeLaRue('À la corbeille', ['deleted_at' => now()]);
    $desaccord = ecoleVueDeLaRue('En désaccord');
    GovernanceCase::query()->forceCreate(['institution_id' => $desaccord->institution_id, 'campus_id' => null, 'opened_by' => $this->relais->id, 'reason' => 'Deux directions']);
    $tenue = ecoleVueDeLaRue('Tenue');
    SchoolMembership::factory()->create(['institution_id' => $tenue->institution_id, 'campus_id' => null, 'role' => RoleEcole::Directeur, 'status' => StatutMandat::Actif]);
    $partie = ecoleVueDeLaRue('Direction partie');
    SchoolMembership::factory()->create(['institution_id' => $partie->institution_id, 'campus_id' => null, 'role' => RoleEcole::Directeur, 'status' => StatutMandat::Retire, 'revoked_at' => now()]);

    expect(nomsPresDuRelais())->toBe(['Direction partie', 'Proposée']);
});

test('une photo retirée ou en cours de retrait ne se redemande pas', function () {
    CampusMedia::factory()->create(['campus_id' => ecoleVueDeLaRue('Photo retirée')->id, 'retired_at' => now()]);

    expect(nomsPresDuRelais())->toBe([]);
});

test('sa contre-visite est reçue, l’école s’efface de sa liste seule, et l’examen la propose en premier', function () {
    $site = ecoleVueDeLaRue('École du Pont');
    ecoleVueDeLaRue('École voisine', ['latitude' => -4.7901, 'longitude' => 11.9001]);
    $fiche = [
        'id' => (string) Str::uuid(), 'type' => 'contre_visite', 'prisLe' => now()->toISOString(), 'nomEnseigne' => 'École du Pont',
        'typeEcole' => 'privee', 'niveaux' => ['primaire'], 'position' => ['latitude' => -4.7901, 'longitude' => 11.9001], 'precisionM' => 8,
        'reponseDoublon' => 'la_meme', 'doublonDe' => $site->id, 'direction' => 'absente',
    ];
    $this->postJson('/api/v1/releves', $fiche)->assertCreated();
    expect(nomsPresDuRelais())->toBe(['École voisine']);

    $autre = User::factory()->create();
    $autre->assignRole('relais');
    $this->actingAs($autre)->withHeader('X-Relais-Auteur', $autre->id);
    expect(nomsPresDuRelais())->toBe(['École du Pont', 'École voisine']);

    $releve = SchoolReport::sole();
    $admin = agentInterne();
    ouvrirEnInterne($admin, route('admin.signalements.examiner', $releve))->assertOk()
        ->assertViewHas('site', fn (?Campus $propose): bool => $propose?->id === $site->id);

    // Une fois l'école reconnue, le relais peut y repasser si la photo manque encore.
    $releve->forceFill(['status' => 'rattache', 'campus_id' => $site->id])->save();
    $this->actingAs($this->relais)->withHeader('X-Relais-Auteur', $this->relais->id);
    expect(nomsPresDuRelais())->toBe(['École du Pont', 'École voisine']);
});

test('la lecture reste bornée, en peu de requêtes, et réservée aux relais', function () {
    foreach (range(1, 6) as $n) {
        ecoleVueDeLaRue('École '.$n);
    }
    DB::enableQueryLog();
    $this->getJson('/api/v1/moi/ecoles-a-completer')->assertOk()->assertJsonCount(6);
    $requetes = collect(DB::getQueryLog())->pluck('query');
    expect($requetes->filter(fn (string $q): bool => str_contains($q, 'from "campuses"') && str_contains($q, 'limit 500')))->toHaveCount(1)
        ->and($requetes->count())->toBeLessThan(9);

    $personne = User::factory()->create();
    $this->actingAs($personne)->withHeader('X-Relais-Auteur', $personne->id)
        ->getJson('/api/v1/moi/ecoles-a-completer')->assertForbidden();
});
