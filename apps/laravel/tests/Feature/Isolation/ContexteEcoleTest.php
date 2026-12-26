<?php

use App\Actions\Mandats\RetirerMandat;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;

test('le compte propose l’école puis la fonction et les deux onglets restent indépendants', function () {
    Notification::fake();
    $this->seed(RoleSeeder::class);
    $compte = User::factory()->create();
    $compte->assignRole('administrateur');
    $centre = Campus::factory()->create(['label' => 'Site Centre']);
    $nord = Campus::factory()->create(['label' => 'Site Nord']);
    $direction = SchoolMembership::factory()->directeurDuSite($centre)->for($compte)->create();
    $page = SchoolMembership::factory()->gestionnaire($centre)->for($compte)->create();
    $autre = SchoolMembership::factory()->directeurDuSite($nord)->for($compte)->create();
    $tiers = SchoolMembership::factory()->create();
    $url = fn ($mandat) => route('ecole.invitations.index', ['mandat' => $mandat->id]);
    $champs = ['modele' => 'page', 'campus_id' => $centre->id, 'email' => 'gestion@example.test'];

    $this->actingAs($compte)->get(route('mon-compte'))->assertOk()
        ->assertSee($centre->institution->name)->assertSee($nord->institution->name)
        ->assertDontSee($tiers->institution->name)->assertSee('Administration');
    $this->get(route('ecole.choisir', $centre->institution))->assertOk()
        ->assertSee('Directeur')->assertSee('Gestionnaire de page')->assertDontSee('Site Nord');
    $this->get(route('ecole.espace', $tiers))->assertNotFound();
    $this->get(route('ecole.espace', $page))->assertOk()->assertDontSee('Inviter une personne');
    $this->get($url($direction))->assertOk()->assertSee('Site Centre')->assertDontSee('Site Nord');
    $this->get($url($autre))->assertOk()->assertSee('Site Nord')->assertDontSee('Site Centre');
    $this->post($url($page), $champs)->assertForbidden();
    $this->post($url($autre), $champs)->assertForbidden();
    $this->post(route('ecole.invitations.store'), $champs)->assertForbidden();
    $this->assertDatabaseCount('school_invitations', 0);
    $this->post($url($direction), $champs)->assertRedirect($url($direction));
    $invitation = SchoolInvitation::sole();
    expect($invitation->inviter_membership_id)->toBe($direction->id);

    app(RetirerMandat::class)->handle($direction, 'Fin de direction');
    $this->post($url($direction), ['email' => 'autre@example.test'] + $champs)->assertNotFound();
    $this->get(route('ecole.espace', $page))->assertOk();
    $destinataire = User::factory()->create(['email' => $champs['email']]);
    $this->actingAs($destinataire)->post(route('mon-compte.invitations.accepter', $invitation))->assertSessionHasErrors('invitation');
    expect($destinataire->schoolMemberships()->exists())->toBeFalse();
    $this->get(route('ecole.espace', $page))->assertNotFound();
});

test('la page de choix ne donne aucune indication sur une école inaccessible', function () {
    $inconnu = Campus::factory()->create();
    $this->actingAs(User::factory()->create())->get(route('mon-compte'))->assertOk()
        ->assertSee('Aucun accès actif')->assertDontSee('Administration')->assertDontSee($inconnu->institution->name);
    $this->get(route('ecole.choisir', $inconnu->institution))->assertNotFound();
});

test('chaque écran nomme l’école du rôle utilisé, et un mandat arrêté s’explique sans rien rouvrir', function (string $etat) {
    $site = Campus::factory()->publiee()->create(['label' => 'Site Centre']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $tiers = SchoolMembership::factory()->create();

    $this->actingAs($mandat->user)->get(route('equipe.index', $mandat))->assertOk()
        ->assertSeeInOrder(['class="contexte"', e($site->institution->name), 'Directeur', 'Site Centre'], false);

    $mandat->update(['status' => $etat, 'revoked_at' => $etat === 'retire' ? now() : null]);
    foreach ([route('ecole.espace', $mandat), route('horaires.fiche', [$mandat, $site]), route('ecole.invitations.index', ['mandat' => $mandat->id])] as $url) {
        $this->get($url)->assertNotFound()->assertSee($etat === 'retire' ? 'Votre accès à cette école a pris fin' : 'Votre accès à cette école est en pause')
            ->assertDontSee($site->institution->name);
    }
    $this->get(route('ecole.espace', $tiers))->assertNotFound()->assertDontSee('Votre accès à cette école');
})->with(['suspendu', 'retire']);

test('Mon compte explique une suspension en cours sans ouvrir la fonction ni informer un autre compte', function () {
    $mandat = SchoolMembership::factory()->suspendu()->create();
    $message = 'Une ou plusieurs de vos fonctions sont suspendues.';
    $this->actingAs($mandat->user)->get(route('mon-compte'))->assertOk()
        ->assertSee($message)->assertSee(route('acces.index'))
        ->assertDontSee(route('ecole.choisir', $mandat->institution));
    $this->actingAs(User::factory()->create())->get(route('mon-compte'))->assertDontSee($message);
    $mandat->forceFill(['ends_at' => now()->subMinute()])->save();
    $this->actingAs($mandat->user)->get(route('mon-compte'))->assertDontSee($message);
});
