<?php

use App\Actions\Ecoles\DiagnostiquerManquesSite;
use App\Actions\Relais\GererMissions;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\RelayMission;
use App\Models\SchoolReport;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();
});

it('F05.1 : un relais collecte librement hors secteur conseillé partout au Congo-Brazzaville, et la suspension ou le changement de compte sur téléphone partagé bloque tout envoi', function () {
    $relaisA = User::factory()->create();
    $relaisA->assignRole(Role::Relais->value);
    $relaisB = User::factory()->create();
    $relaisB->assignRole(Role::Relais->value);

    // Collecte spontanée sans lot ni zone conseillée (ex. Owando, loin de Pointe-Noire)
    $releveId = (string) Str::uuid();
    $fiche = [
        'id' => $releveId,
        'lotId' => null,
        'type' => 'releve',
        'prisLe' => now()->toISOString(),
        'nomEnseigne' => 'Collège Spontané d’Owando',
        'typeEcole' => 'publique',
        'niveaux' => ['college'],
        'position' => ['latitude' => -0.481, 'longitude' => 15.899],
        'precisionM' => 14,
        'direction' => 'absente',
    ];

    $this->actingAs($relaisA)->withHeader('X-Relais-Auteur', $relaisA->id)
        ->postJson('/api/v1/releves', $fiche)
        ->assertCreated()
        ->assertJsonPath('reponse', 'recu');

    // Rejeu double synchronisation : idempotent sans doublon
    $this->postJson('/api/v1/releves', $fiche)
        ->assertOk()
        ->assertJsonPath('reponse', 'deja_recu');
    expect(SchoolReport::query()->count())->toBe(1);

    // Téléphone partagé : Relais B connecté mais en-tête auteur de Relais A -> 401, aucune fuite des fiches de A
    $this->actingAs($relaisB)->withHeader('X-Relais-Auteur', $relaisA->id)
        ->postJson('/api/v1/releves', ['id' => (string) Str::uuid()] + $fiche)
        ->assertUnauthorized();
    $this->actingAs($relaisB)->withHeader('X-Relais-Auteur', $relaisB->id)
        ->getJson('/api/v1/moi/releves')
        ->assertExactJson([]);

    // Suspension du rôle relais : revérification immédiate bloque la reconnexion et tout envoi
    $relaisA->removeRole(Role::Relais->value);
    $this->actingAs($relaisA)->withHeader('X-Relais-Auteur', $relaisA->id)
        ->getJson('/api/v1/moi')
        ->assertForbidden();
    $this->actingAs($relaisA)->withHeader('X-Relais-Auteur', $relaisA->id)
        ->postJson('/api/v1/releves', ['id' => (string) Str::uuid()] + $fiche)
        ->assertForbidden();
});

it('F05.2 : une ancienne visite confiée, restée ouverte, ne retient plus la relance et reste en base', function () {
    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais->value);
    $site = Campus::factory()->publiee()->create(['public_number' => 750201, 'public_slug' => 'ecole-f052', 'city' => 'Pointe-Noire']);
    $avant = app(DiagnostiquerManquesSite::class)->evaluer($site);
    expect($avant['recommandation_terrain'])->toContain('relance à distance');

    app(GererMissions::class)->confier(agentInterne('decideur'), ['relay_id' => $relais->id, 'campus_id' => $site->id, 'city' => 'Pointe-Noire', 'title' => 'Vérifier les horaires', 'amount_xaf' => 500]);

    // Plus personne ne peut la clore : elle ne compte plus parmi les suivis à attendre.
    expect(app(DiagnostiquerManquesSite::class)->evaluer($site))->toBe($avant)
        ->and(RelayMission::query()->where('campus_id', $site->id)->where('status', 'ouverte')->count())->toBe(1);
});
