<?php

use App\Enums\Role;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('F07.1 : un compte neuf reste neutre, une adresse réattribuée ne récupère aucun accès tiers et les démarches actives/passées sont visibles au seul auteur', function () {
    $compteNeuf = User::factory()->create();
    $this->actingAs($compteNeuf)->get(route('mon-compte'))
        ->assertOk()
        ->assertDontSeeText('Mes écoles')
        ->assertSee(route('mon-compte.demandes'));
    $this->get(route('mon-compte.demandes'))->assertOk()
        ->assertSee(route('signalements.index'))
        ->assertSee(route('representation.index'))
        ->assertSee(route('candidature.index'));

    // Compte A accepte une invitation puis change d'adresse ; Compte B prend l'ancienne adresse -> aucune fuite
    $site = Campus::factory()->publiee()->create(['public_number' => 770101, 'public_slug' => 'ecole-f071']);
    $compteA = User::factory()->create(['email' => 'reutilise@example.test']);
    $invAcceptee = SchoolInvitation::factory()->gestionnaire($site)->create([
        'email' => 'reutilise@example.test',
        'recipient_id' => $compteA->id,
    ]);
    $this->actingAs($compteA)->post(route('mon-compte.invitations.accepter', $invAcceptee))->assertRedirect();

    $compteA->update(['email' => 'nouvelle-a@example.test']);
    $compteB = User::factory()->create(['email' => 'reutilise@example.test']);

    $this->actingAs($compteB)->get(route('mon-compte'))
        ->assertOk()
        ->assertDontSeeText('Mes écoles')
        ->assertDontSeeText($site->institution->name);
    expect($compteB->schoolMemberships()->count())->toBe(0);

    // Démarche de représentation suivie dans Mon compte avec son état et sa suite
    $demande = RepresentationRequest::factory()->create([
        'user_id' => $compteB->id,
        'campus_id' => $site->id,
        'status' => 'precision',
    ]);
    $this->actingAs($compteB)->get(route('mon-compte'))
        ->assertOk()
        ->assertSeeText('Représentation d’école à compléter')
        ->assertSeeText('Représentation d’école')
        ->assertSeeText('Précision attendue de votre part');

    // Compte A ne voit pas la démarche de Compte B
    $this->actingAs($compteA)->get(route('mon-compte'))
        ->assertOk()
        ->assertDontSeeText('Précision attendue de votre part');
    expect($demande->user_id)->toBe($compteB->id);
});

it('F07.2 : fermer mes autres sessions révoque les sessions distantes sans couper la session courante et exige le mot de passe', function () {
    $compte = User::factory()->create(['password' => 'Secret-NTanova-2026!']);

    // Mauvais mot de passe refusé
    $this->actingAs($compte)->post(route('mon-compte.sessions.fermer'), [
        'mot_de_passe_sessions' => 'MauvaisMotDePasse',
    ])->assertSessionHasErrors('mot_de_passe_sessions');

    // Autre session enregistrée en base (driver database ou browser_connections)
    DB::table('sessions')->insert([
        'id' => 'autre-appareil-f072',
        'user_id' => $compte->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'TestBrowser',
        'payload' => 'e30=',
        'last_activity' => now()->timestamp,
    ]);

    config(['session.driver' => 'database']);
    $this->actingAs($compte)->post(route('mon-compte.sessions.fermer'), [
        'mot_de_passe_sessions' => 'Secret-NTanova-2026!',
    ])->assertRedirect(route('mon-compte.profil'))->assertSessionHas('status');

    expect(DB::table('sessions')->where('id', 'autre-appareil-f072')->exists())->toBeFalse();
});

it('F07.3 : la seule direction active demande une fermeture : vacance anticipée, aucune suppression d’école, diagnostic minimal pour l’assistance', function () {
    $ecole = Institution::factory()->create(['name' => 'Complexe F073']);
    $site = Campus::factory()->publiee()->for($ecole)->create(['public_number' => 770301, 'public_slug' => 'complexe-f073']);
    $directeur = SchoolMembership::factory()->directeurEtablissement($ecole)->create();

    $this->actingAs($directeur->user)
        ->post(route('aide.ouvrir'), ['motif' => 'fermeture', 'accord' => '1'])
        ->assertRedirect();

    $cas = AccessCase::sole();
    // Aucune suppression d'école ni révocation de mandat automatique
    expect($ecole->fresh()->trashed())->toBeFalse()
        ->and($site->fresh()->trashed())->toBeFalse()
        ->and($directeur->fresh()->revoked_at)->toBeNull();

    // L'agent d'assistance voit la vacance anticipée sans accéder aux dossiers scolaires ni à l'email
    $agent = agentInterne('assistance');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->get(route('aide.assistance.consulter', $cas))
        ->assertOk()
        ->assertSeeText('1 lieu n’aura plus de direction : cette personne est seule à y diriger.')
        ->assertSeeText('Aucun élève n’est retiré, aucune école n’est supprimée.')
        ->assertDontSee($directeur->user->email)
        ->assertDontSeeText('Complexe F073');

    // Une promotion en administrateur exige de se reconnecter : la session ouverte avant ne suffit pas.
    Role::Administrateur->preparer();
    $directeur->user->assignRole(Role::Administrateur->value);
    $this->actingAs($directeur->user)->get(route('admin'))->assertRedirect(route('login'));
});
