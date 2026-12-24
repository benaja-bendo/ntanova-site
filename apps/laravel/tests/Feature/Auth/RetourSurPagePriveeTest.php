<?php

use App\Http\Middleware\ExigerEssaiScolaire;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\PublicRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as Adresse;
use Illuminate\Support\Facades\Route;

/*
 * Au retour sur un onglet, le navigateur redemande la page en HEAD avant de la montrer (resources/js/app.js).
 * Une réponse différente de la visite recharge la page et efface la saisie en cours.
 */
test('chaque page privée, école et administration, répond à la vérification comme à la visite', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 710004, 'public_slug' => 'les-palmiers']);
    $mandat = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $compte = $mandat->user;
    $famille = User::factory()->create();
    $agent = agentInterne();
    CampusCycle::factory()->for($site)->create();
    $formation = CampusProgram::factory()->for($site)->create(['sessions' => [['code' => 'soir', 'title' => 'Groupe du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00', 'status' => 'inscriptions_ouvertes']]]);
    $demande = ProgramProposal::factory()->create([
        'campus_id' => $site->id, 'author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null,
        'payload' => null, 'proposed_at' => null, 'missing' => 'offre', 'status' => 'recue',
        'evidence' => ['question' => 'Quels cours ?', 'origine' => 'relecture', 'contact' => today()->toDateString(), 'canal' => 'appel', 'recu' => today()->toDateString(), 'reponse' => 'Anglais'],
    ]);
    $question = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $famille->id]);

    $commun = ['site' => $site->id, 'numero' => $site->public_number, 'mandat' => $mandat->id, 'ecole' => $site->institution_id,
        'membre' => SchoolMembership::factory()->gestionnaire($site)->create()->id];
    $preparations = [
        ['operation' => 'creer'], ['operation' => 'ajouter_groupe', 'formation' => $formation->id],
        ['operation' => 'corriger', 'formation' => $formation->id], ['operation' => 'retirer', 'formation' => $formation->id],
        ['operation' => 'modifier_groupe', 'formation' => $formation->id, 'groupe' => 'soir'], ['operation' => 'retirer_groupe', 'formation' => $formation->id, 'groupe' => 'soir'],
    ];
    $variantes = [
        'admin.groupe' => array_map(fn ($groupe) => compact('groupe'), ['relais', 'publications', 'acces', 'plus']),
        'admin.messages.detail' => [['reference' => PublicRequest::factory()->create()->getKey()]],
        'admin.signalements.examiner' => [['id' => SchoolReport::factory()->create()->id]],
        'aide.assistance.consulter' => [['id' => AccessCase::factory()->create()->id]],
        'aide.acces.consulter' => [['id' => AccessCase::factory()->create(['queue' => 'acces'])->id]],
        'promoteur.voir' => [['titre' => SchoolOwnership::factory()->for($site->institution)->for($compte)->create()->id]],
        'dialogue.lire' => [['id' => $question->id]],
        'ecole.page.questions.lire' => [['id' => $question->id]],
        'ecole.dialogue.lire' => [['id' => $question->id]],
        'admin.formations.completer' => [['demande' => $demande->id]],
        'admin.formations.preparer' => $preparations,
        'ecole.page.formations.preparer' => $preparations,
        'ecole.formations.preparer' => $preparations,
        'ecole.page.accords.index' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'accords.index' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'admin.accords.site' => [['rubrique' => 'telephone'], ['rubrique' => 'frais']],
        'admin.rubriques.site' => array_map(fn ($rubrique) => compact('rubrique'), array_keys(CampusSectionProposal::RUBRIQUES)),
        'ecole.rubriques.site' => array_map(fn ($rubrique) => compact('rubrique'), array_keys(CampusSectionProposal::RUBRIQUES)),
        'ecole.page.rubrique' => array_map(fn ($slug) => compact('slug'), array_values(CampusSectionProposal::SLUGS)),
    ];
    // Un fichier n'est pas une page, un lien de courrier renvoie ailleurs ; l'application du relais a sa propre vérification.
    $sansPage = ['mon-compte.adresse.confirmer', 'admin.signalements.photo', 'admin.rubriques.apercu', 'ecole.page.rubrique.apercu', 'ecole.rubriques.apercu', 'relais'];

    $pages = collect(Route::getRoutes()->getRoutesByMethod()['GET'])
        ->filter(fn (Adresse $page) => in_array('auth', $page->gatherMiddleware(), true) && ! in_array($page->getName(), $sansPage, true))
        ->reject(fn (Adresse $page) => str_contains(implode(' ', $page->gatherMiddleware()), ExigerEssaiScolaire::class));
    $ecarts = [];
    foreach ($pages as $page) {
        $personne = match (true) {
            str_starts_with($page->uri(), 'admin') => $agent,
            in_array($page->getName(), ['dialogue.ecrire', 'dialogue.lire'], true) => $famille,
            default => $compte,
        };
        $this->actingAs($personne)->withSession($personne->is($agent) ? preuveDeSecondFacteur($agent) : []);
        foreach ($variantes[$page->getName()] ?? [[]] as $variante) {
            $adresse = route($page->getName(), array_intersect_key($commun + $variante, array_flip($page->parameterNames())));
            $visite = $this->get($adresse)->getStatusCode();
            $verification = $this->head($adresse, ['Accept' => 'application/json', 'X-CSRF-TOKEN' => 'preuve'])->getStatusCode();
            // Une ancienne adresse redirige vers la nouvelle, dans les deux cas.
            if (! in_array($visite, [200, 302], true) || $verification !== $visite) {
                $ecarts[] = $page->getName().' '.implode(' ', $variante)." : visite {$visite}, vérification {$verification}";
            }
        }
    }
    expect($ecarts)->toBe([])->and($pages->count())->toBeGreaterThan(70);
});
