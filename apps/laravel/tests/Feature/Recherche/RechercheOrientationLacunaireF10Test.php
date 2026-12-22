<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use Tests\Fixtures\JeuRecherche;

it('F10.1-F10.4 : gère un jeu lacunaire (rythmes absents, sans GPS ETB-01, sans rayon prétendu, tarifs annuels non divisés, sans cookie)', function () {
    JeuRecherche::creer();

    // ETB-01 sans GPS, avec un seul cycle primaire (ne garantit pas CM2) et une formation sans rythme renseigné
    $etb01 = Campus::factory()->publiee()->create([
        'public_number' => 795101,
        'public_slug' => 'ecole-lacunaire-etb01',
        'city' => 'Owando',
        'district' => 'Centre',
        'latitude' => null,
        'longitude' => null,
        'landmark' => 'Près de la préfecture',
    ]);
    CampusCycle::factory()->for($etb01)->create(['cycle' => 'primaire']);
    CampusCycle::factory()->for($etb01)->create(['cycle' => 'autre_formation']);
    $progSansRythme = CampusProgram::factory()->for($etb01)->create([
        'cycle' => 'autre_formation',
        'title' => 'Anglais général',
        'public_code' => 'anglais-general',
        'schedules' => [],
        'sessions' => [],
    ]);
    // Frais annuel 120 000 FCFA -> NE DOIT JAMAIS être divisé en 10 000 FCFA/mois pour satisfaire frais=0-15000
    CampusFee::factory()->for($etb01)->create([
        'cycle' => 'autre_formation',
        'program_id' => $progSansRythme->id,
        'minimum' => 120000,
        'maximum' => 120000,
        'period' => 'annee',
        'confirmed_on' => now('Africa/Brazzaville')->toDateString(),
    ]);

    // 1. ETB-01 apparaît dans la liste publique (sans cookie) et dans horsCarte côté GeoJSON, jamais dans features
    $this->get('/ecoles/?ville=Owando')
        ->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertSeeText($etb01->institution->name);

    $geo = $this->get('/carte/ecoles.geojson?ville=Owando')->assertOk();
    expect($geo->json('features'))->toHaveCount(0)
        ->and($geo->json('horsCarte'))->toHaveCount(1)
        ->and($geo->json('total'))->toBe(1);

    // 2. Un rythme inconnu NE satisfait PAS une contrainte stricte (anglais soir)
    $this->get('/ecoles/?q=anglais+soir&ville=Owando')
        ->assertOk()
        ->assertDontSeeText($etb01->institution->name);

    // 3. Un tarif annuel 120 000 n'est JAMAIS divisé en mensuel pour matcher 0-15000
    $this->get('/ecoles/?frais=0-15000&ville=Owando')
        ->assertOk()
        ->assertDontSeeText($etb01->institution->name);

    // 4. Recherche « CM2 » sur Owando : le simple cycle primaire ne garantit pas CM2 -> pas de faux positif CM2
    $this->get('/ecoles/?q=CM2&ville=Owando')
        ->assertOk()
        ->assertDontSeeText($etb01->institution->name);

    // 5. « primaire » et filtre niveau=P sur Owando donnent exactement ETB-01
    $this->get('/ecoles/?q=primaire&ville=Owando')->assertOk()->assertSeeText($etb01->institution->name);
    $this->get('/ecoles/?niveau=P&ville=Owando')->assertOk()->assertSeeText($etb01->institution->name);

    // 6. Sans position utilisateur, ?rayon=3000 ne prétend pas filtrer côté serveur et n'exclut pas ETB-01 de la liste HTML sans JS
    $this->get('/ecoles/?ville=Owando&rayon=3000')
        ->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertSeeText($etb01->institution->name);
});

it('F10.5-F10.6 : parcours d’orientation, lieux sans école connue et pages publiques accessibles sans compte ni cookie', function () {
    JeuRecherche::creer();

    // Orientation accessible sans compte ni cookie
    $this->get('/orienter/')
        ->assertOk()
        ->assertHeaderMissing('Set-Cookie')
        ->assertSeeText('S’orienter');

    // Pages éditoriales et lieux en lecture seule accessibles sans compte ni cookie
    foreach (['/', '/ecoles/', '/villes/', '/pour-les-ecoles/', '/methode/', '/donnees/'] as $chemin) {
        $this->get($chemin)->assertOk()->assertHeaderMissing('Set-Cookie');
    }

    // Formulaires publics accessibles sans compte (avec jeton CSRF pour la soumission)
    foreach (['/contribuer/', '/contact/'] as $chemin) {
        $this->get($chemin)->assertOk();
    }
});
