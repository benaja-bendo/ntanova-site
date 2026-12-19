<?php

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

test('un départ complet clôt les suspensions et les invitations sans toucher à une autre école ni au relais', function () {
    $personne = agentInterne('relais');
    $site = Campus::factory()->create();
    $ecole = $site->institution;
    $direction = SchoolMembership::factory()->directeurEtablissement($ecole)->for($personne)->create();
    $autre = SchoolMembership::factory()->gestionnaire()->for($personne)->create();
    $suspendu = SchoolMembership::factory()->gestionnaire($site)->for($personne)->suspendu()->create();
    $accepte = SchoolMembership::factory()->gestionnaire($site)->create(['granted_by' => $personne->id]);
    $attente = app(InviterDansUneEcole::class)->handle($personne, 'autre@exemple.test', RoleEcole::GestionnaireDePage, $ecole, $site, mandat: $direction);
    $this->actingAs($personne)->get(route('acces.index'))->assertSee('Suspendu')->assertSee($ecole->name);
    $get = route('acces.consequences', $ecole);
    $post = route('acces.quitter', $ecole);
    $preuve = $this->get($get)->assertOk()->assertSee('Le poste pourra rester vacant')->viewData('preuve');
    $demande = RepresentationRequest::factory()->create(['user_id' => $personne->id, 'campus_id' => $site->id]);
    $this->post($post, ['preuve' => $preuve, 'confirmation' => 1])->assertConflict();
    $preuve = $this->get($get)->viewData('preuve');
    $this->post($post, ['preuve' => $preuve, 'confirmation' => 1])->assertSessionHasNoErrors();
    $this->get(route('ecole.espace', $autre))->assertOk();
    $this->get(route('ecole.espace', $direction))->assertNotFound();
    $this->get(route('relais'))->assertOk();
    expect($demande->refresh()->status)->toBe('retiree')
        ->and($suspendu->refresh()->status)->toBe(StatutMandat::Retire)->and($accepte->refresh()->status)->toBe(StatutMandat::Actif)
        ->and($attente->refresh()->status)->toBe(StatutInvitation::Annulee)
        ->and(SchoolMembership::query()->vacances()->sole()->id)->toBe($direction->id)
        ->and($personne->hasRole(Role::Relais))->toBeTrue();
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.gouvernance.index'))->assertSee('Direction vacante');
});

test('la restitution d’un mandat ne cède jamais la propriété et le départ du promoteur ouvre un examen', function () {
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $autre = SchoolMembership::factory()->gestionnaire($site)->for($direction->user)->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $site->institution_id, 'user_id' => $direction->user_id]);
    $url = route('acces.consequences', [$site->institution, 'mandat' => $direction->id]);
    $post = route('acces.quitter', $site->institution);
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $preuve = $this->actingAs($direction->user)->get($url)->assertOk()->assertDontSee('Gestionnaire de page')->viewData('preuve');
    $this->post($post, ['preuve' => $preuve, 'confirmation' => 1])->assertConflict();
    $this->post($post, ['preuve' => $preuve, 'confirmation' => 1, 'mandat' => $direction->id])->assertSessionHasNoErrors();
    $this->get(route('ecole.espace', $autre))->assertOk();
    $this->get(route('promoteur.voir', $titre))->assertOk()->assertSee('Direction vacante');
    $preuve = $this->get(route('acces.consequences', $site->institution))->assertSee('cession de propriété')->viewData('preuve');
    $this->post($post, ['preuve' => $preuve, 'confirmation' => 1])->assertSessionHasNoErrors();
    $this->get(route('promoteur.voir', $titre))->assertNotFound();
    expect(GovernanceCase::sole()->closed_at)->toBeNull()->and($titre->refresh()->revoked_at)->not->toBeNull();
});
