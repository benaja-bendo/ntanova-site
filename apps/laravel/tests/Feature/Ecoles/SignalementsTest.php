<?php

use App\Actions\Ecoles\RecevoirSignalement;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

function ecoleFictive(string $ville = 'Ouesso'): array
{
    return ['envoi' => (string) Str::uuid(), 'nom' => 'École des Plateaux', 'ville' => $ville, 'quartier' => 'Centre', 'type' => 'privee', 'precision' => 'En face de la gare'];
}

function identifierSite(array $champs = []): array
{
    return [...ecoleFictive(), 'revision' => 1, 'geste' => 'creer', 'message' => 'Lieu vérifié', 'libelle' => 'Centre', 'compare' => 1, ...$champs];
}

test('la provenance est établie sans créer de compte ni confier le moindre accès', function () {
    $auteur = User::factory()->create();
    $agent = agentInterne('decideur');
    $this->actingAs($auteur)->get(route('signalements.index'))->assertOk();
    $this->post(route('signalements.envoyer'), ecoleFictive() + ['source' => 'relais'])->assertSessionHasErrors('source');
    foreach (['particulier', 'direction'] as $origine) {
        $champs = ecoleFictive() + ['source' => $origine];
        $this->post(route('signalements.envoyer'), $champs)->assertRedirect();
        $this->post(route('signalements.envoyer'), $champs)->assertRedirect();
    }
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.signalements.creer'), ecoleFictive())->assertRedirect();
    $this->get(route('admin.signalements.index'))->assertOk()->assertSee('Déclaration de l’école');
    expect(SchoolReport::count())->toBe(3)->and(Institution::count())->toBe(0);
    $item = SchoolReport::where('origin', 'administration')->sole();
    $url = route('admin.signalements.decider', $item);
    $this->post($url, identifierSite(['compare' => 0]))->assertSessionHasErrors('compare');
    $this->post($url, identifierSite())->assertRedirect()->assertSessionHasNoErrors();
    $this->post($url, identifierSite())->assertConflict();
    $this->get(route('annuaire'))->assertDontSee('Plateaux');
    $second = SchoolReport::where('origin', 'direction')->sole();
    $this->get(route('admin.signalements.examiner', $second))->assertOk()->assertSee('Centre');
    $this->post(route('admin.signalements.decider', $second), identifierSite(['geste' => 'rattacher', 'site' => $item->refresh()->campus_id]))->assertRedirect()->assertSessionHasNoErrors();
    expect($second->refresh()->campus_id)->toBe($item->campus_id)
        ->and(Institution::count())->toBe(1)->and(Campus::count())->toBe(1)->and(User::count())->toBe(2)->and(SchoolMembership::count())->toBe(0);
});

test('la comparaison des homonymes, un autre campus et le doute sur un transfert ne fusionnent aucune école', function () {
    $agent = agentInterne('decideur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $this->post(route('admin.signalements.decider', SchoolReport::factory()->create(['city' => 'Ouesso'])), identifierSite(['ville' => 'Ouesso']))->assertSessionHasNoErrors();
    $centre = Campus::where('city', 'Ouesso')->sole();
    // Un homonyme d'une autre ville se signale, et se crée après une réponse.
    $homonyme = route('admin.signalements.decider', SchoolReport::factory()->create());
    $this->post($homonyme, identifierSite(['ville' => 'Pointe-Noire']))->assertSessionHasErrors('reponse');
    $this->post($homonyme, identifierSite(['ville' => 'Pointe-Noire', 'reponse' => 'autre', 'vues' => [$centre->id], 'raison' => 'Une autre ville']))->assertSessionHasNoErrors();
    $direction = SchoolMembership::factory()->directeurEtablissement($centre->institution)->create();
    $nouveau = SchoolReport::factory()->create(['city' => 'Dolisie']);
    $this->get(route('admin.signalements.examiner', $nouveau))->assertSee('Pointe-Noire')->assertSee('Ouesso');
    $url = route('admin.signalements.decider', $nouveau);
    $params = identifierSite(['ville' => 'Dolisie', 'geste' => 'ajouter', 'ecole' => $centre->institution_id]);
    $this->post($url, $params)->assertSessionHasErrors('portee');
    $this->post($url, $params + ['portee' => '1'])->assertSessionHasNoErrors();
    // Un promoteur de tout l'établissement couvrira lui aussi le nouveau site.
    $titre = SchoolOwnership::factory()->create();
    $autreSite = SchoolReport::factory()->create();
    $ajout = identifierSite(['ville' => 'Sibiti', 'geste' => 'ajouter', 'ecole' => $titre->institution_id]);
    $this->post(route('admin.signalements.decider', $autreSite), $ajout)->assertSessionHasErrors('portee');
    $this->post(route('admin.signalements.decider', $autreSite), $ajout + ['portee' => '1'])->assertSessionHasNoErrors();
    $doute = SchoolReport::factory()->create();
    $this->post(route('admin.signalements.decider', $doute), identifierSite(['geste' => 'examen', 'site' => $centre->id]))->assertSessionHasNoErrors();
    expect($doute->refresh()->status)->toBe('examen')->and($doute->campus_id)->toBeNull()->and(Institution::count())->toBe(3)
        ->and($centre->institution->campuses()->count())->toBe(2)->and(SchoolMembership::sole()->id)->toBe($direction->id);
});

test('seul le déclarant répond ou retire sa démarche et aucun tiers ne lit sa précision', function () {
    $item = SchoolReport::factory()->create();
    $agent = agentInterne('decideur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.signalements.decider', $item), identifierSite(['geste' => 'preciser', 'message' => 'Quel repère ?']))->assertSessionHasNoErrors();
    $url = route('signalements.reagir', $item);
    $this->actingAs(User::factory()->create())->get(route('signalements.index'))->assertDontSee('Quel repère');
    $this->post($url, ['geste' => 'retirer', 'revision' => 2])->assertNotFound();
    $this->actingAs(User::find($item->author_id))->post($url, ['geste' => 'repondre', 'revision' => 2, 'message' => 'Près du marché'])->assertRedirect();
    $this->post($url, ['geste' => 'retirer', 'revision' => 3])->assertRedirect();
    expect($item->refresh()->status)->toBe('retire')->and($item->dialogue)->toHaveCount(3);
});

test('le relevé du pilote conserve sa provenance et son propriétaire sans imposer de lot ouvert', function () {
    $agent = agentInterne('decideur');
    Role::Relais->preparer();
    $agent->assignRole('relais');
    $champs = ['id' => (string) Str::uuid(), 'lotId' => null, 'type' => 'releve', 'corrigeReleveId' => null, 'position' => ['latitude' => 1.61, 'longitude' => 16.05],
        'precisionM' => 18, 'prisLe' => now()->toIso8601String(), 'reponseDoublon' => null, 'doublonDe' => null,
        'nomEnseigne' => 'Institut des Palmiers', 'niveaux' => ['superieur'], 'typeEcole' => 'publique', 'programme' => null,
        'programmesVus' => 'A, C', 'programmesEnPhoto' => true, 'formationsVues' => [['intitule' => 'BTS']], 'repere' => 'Rond-point', 'numeroEnseigne' => null,
        'direction' => 'absente', 'repasser' => 'lundi', 'vusSurPlace' => ['eau'], 'cloture' => 'oui'];
    $champs['precisionM'] = 18.0;
    $action = app(RecevoirSignalement::class);
    $item = $action->terrain($agent, $agent->id, $champs);
    // Tout ce que le téléphone envoie est conservé, et le même envoi rejoué reste « déjà reçu ».
    expect($item->origin)->toBe('relais')->and(array_diff_key($champs, $item->evidence))->toBe([])
        ->and($action->terrain($agent, $agent->id, $champs)->id)->toBe($item->id)
        ->and(fn () => $action->terrain($agent, (string) Str::uuid(), $champs))->toThrow(HttpException::class);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.signalements.decider', $item), identifierSite())->assertForbidden();
    $agent->removeRole('relais');
    expect(fn () => $action->terrain($agent, $agent->id, $champs))->toThrow(HttpException::class);
    expect(Institution::count())->toBe(0)->and(SchoolReport::count())->toBe(1);
});
