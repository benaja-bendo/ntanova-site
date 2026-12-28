<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Support\ExempleFictif;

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
        ->assertSeeText(['Exemple fictif', 'À l’étude'])->assertSee('motif=raconter');
});

it('fait retrouver son école avant toute démarche, dans le cadre de la vitrine', function () {
    $page = $this->get('/pour-les-ecoles/')->assertOk()->assertCookieMissing(config('session.cookie'))
        ->assertSee('class="vitrine"', false)->assertSee('class="pied-accueil"', false)
        ->assertSeeInOrder(['Les familles vous posent souvent les mêmes questions', 'Nom de l’établissement ou numéro de fiche', 'Retrouver mon école', 'Voir un exemple de fiche', 'Accéder à mon espace', 'Réservé aux personnes déjà invitées'])
        ->assertSeeText(['J’ai un code de liaison', 'Je représente cette école', 'Proposer une correction', 'Mon école est absente', 'Demander un retrait', 'Répondre à une invitation', 'Suivre ma demande d’accès']);
    // Sans JavaScript : un formulaire ordinaire vers la liste, et des liens ordinaires vers chaque démarche.
    $page->assertSee('action="'.route('annuaire').'/" method="get"', false);
    foreach ([route('representation.index'), route('contact.liaison').'/', route('mon-compte').'#invitations', ...array_map(fn ($type) => e(route('contribuer').'/?type='.$type.'&depuis=pour-les-ecoles'), ['erreur', 'manque', 'retrait'])] as $lien) {
        $page->assertSee('href="'.$lien.'"', false);
    }
});

it('montre le même exemple inventé sur la page des écoles et sur la fiche d’exemple, sans le mettre dans l’annuaire', function () {
    $exemple = ExempleFictif::ecole();
    foreach (['/pour-les-ecoles/', '/demo/fiche-ecole/'] as $chemin) {
        $this->get($chemin)->assertOk()->assertSeeText([
            $exemple['nom'], $exemple['lieu'], $exemple['repere'], $exemple['horaires'][0]['heures'],
            $exemple['frais'][0]['lignes'][0]['scolarite'], ExempleFictif::NON_INDIQUE,
        ]);
    }
    $this->get('/demo/fiche-ecole/')->assertHeader('X-Robots-Tag', 'noindex')->assertSeeText('Cette école est inventée');
    expect(Campus::query()->count())->toBe(0);
});

it('laisse la direction reconnaître son site par son nom, son lieu et son numéro', function () {
    $ecole = Institution::factory()->create(['name' => 'Institut fictif des Passerelles']);
    foreach ([[812371, 'Bacongo', 'Brazzaville'], [812372, 'Tié-Tié', 'Pointe-Noire'], [812373, 'Moungali', 'Brazzaville']] as [$numero, $quartier, $ville]) {
        Campus::factory()->publiee()->for($ecole)->create(['public_slug' => 'passerelles', 'public_number' => $numero, 'district' => $quartier, 'city' => $ville]);
    }
    $this->get('/ecoles/?q=812371')->assertOk()->assertSeeText(['1 résultat', 'Bacongo', 'nº 812371'])->assertDontSeeText('nº 812372');
    $this->get('/ecoles/?q=Passerelles')->assertOk()->assertSeeText(['3 résultats', 'nº 812371', 'nº 812372', 'nº 812373', 'Tié-Tié', 'Moungali']);
    $this->get('/ecoles/?q=zzxqj')->assertOk()->assertSeeText(['Aucun résultat', 'Modifier la recherche', 'Signaler une école absente']);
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
