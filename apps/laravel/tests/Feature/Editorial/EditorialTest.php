<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;

it('conserve les pages de confiance, les liens partagés et une seule balise de titre principal', function (string $chemin, array $ancres) {
    $reponse = $this->get('/'.$chemin.'/')->assertOk()->assertCookieMissing(config('session.cookie'))
        ->assertSee('<meta name="description"', false)->assertSee('rel="canonical"', false)
        ->assertDontSee('href="/pour-les-ecoles/outils/', false);
    foreach ($ancres as $ancre) {
        $reponse->assertSee('id="'.$ancre.'"', false);
    }
    expect(substr_count($reponse->getContent(), '<h1'))->toBe(1);
})->with([
    ['methode', ['m-entrees', 'm-mentions', 'mentions', 'm-champs', 'informations', 'position', 'references', 'm-photos', 'm-frais', 'jamais-achete', 'm-corriger', 'dater-corriger', 'limites']],
    ['a-propos', ['a-mission', 'a-org', 'ce-que-nous-faisons', 'a-per', 'ce-que-nous-publions', 'a-mod', 'transparence']],
    ['donnees', ['fiches', 'cycles', 'mentions', 'preuves', 'fraicheur', 'photos-references', 'export', 'conditions']],
    ['confidentialite', ['ce-que-nous-gardons', 'ou-sont-les-donnees', 'visiteurs', 'compte-et-ecoles', 'relais', 'enfants', 'droits']],
    ['mentions-legales', ['editeur', 'hebergement', 'creditsetlicences', 'signaler']],
    ['pour-les-ecoles', ['e-fiche', 'referencer', 'e-com', 'e-outils', 'ou-exemple', 'titre-conditions', 'titre-questions']],
]);

it('regroupe les outils sur la page des écoles et propose de vraies démarches', function () {
    $this->get('/pour-les-ecoles/outils/')->assertStatus(301)->assertRedirect(route('directions').'/');
    $this->get('/pour-les-ecoles/')->assertSee(route('contact.liaison').'/')
        ->assertSee(route('annuaire').'/')->assertSee('name="q"', false)
        ->assertSeeText(['Exemple fictif', 'Pistes à l’étude'])->assertSee('motif=raconter');
});

it('distingue les établissements de leurs sites publiés et les sources de chaque chiffre', function () {
    $institution = Institution::factory()->create();
    $site = Campus::factory()->publiee()->for($institution)->create(['public_slug' => 'test', 'public_number' => 812361, 'origin' => 'school', 'city' => 'Ville fictive', 'surveyed_at' => '2026-11-08 23:38:00']);
    Campus::factory()->publiee()->for($institution)->create(['public_slug' => 'test', 'public_number' => 812362, 'city' => 'Ville fictive']);
    $prive = Campus::factory()->brouillon()->create(['city' => 'Ville privée', 'public_slug' => 'test', 'public_number' => 812363]);
    foreach ([$site, $prive] as $campus) {
        CampusCycle::factory()->create(['campus_id' => $campus->id]);
        CampusProgram::factory()->create(['campus_id' => $campus->id]);
    }
    $reponse = $this->get('/donnees/')->assertOk()->assertSeeText(['Ville fictive', '9 novembre 2026'])->assertDontSee('Ville privée');
    $stats = $reponse->viewData('statistiques');
    expect($stats->total)->toBe(2)->and($stats->etablissements)->toBe(1)
        ->and($stats->passages)->toBe(1)->and($stats->declarations)->toBe(1)
        ->and($reponse->viewData('formations'))->toBe(1)->and($reponse->viewData('niveaux')['S'])->toBe(1);
});

it('ne révèle aucun destinataire d’alerte et ne publie que les coordonnées configurées', function () {
    config(['contributions.responsable' => 'Équipe fictive', 'contributions.alerte' => 'prive@exemple.test', 'contributions.courriel' => 'public@exemple.test', 'contributions.hebergement' => 'Hôte fictif', 'contributions.stockage' => 'Localité fictive']);
    $this->get('/mentions-legales/')->assertSeeText(['Équipe fictive', 'public@exemple.test', 'Hôte fictif', 'Localité fictive'])->assertDontSee('prive@exemple.test');
    $this->get('/confidentialite/')->assertSeeText('Localité fictive')->assertDontSee('prive@exemple.test');
});
