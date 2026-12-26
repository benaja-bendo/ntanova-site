<?php

use App\Enums\Role;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\Navigation\MenuAdministration;

beforeEach(function () {
    $this->agent = agentInterne('gestionnaire_acces');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

test('une personne se cherche par son nom, son adresse ou son école, et l’adresse cherchée ne passe jamais dans celle de la page', function (string $cherche) {
    $site = Campus::factory()->publiee()->create();
    $site->institution->update(['name' => 'École des Bégonias']);
    $personne = User::factory()->create(['name' => 'Héloïse Direction', 'email' => 'heloise.direction@example.test']);
    SchoolMembership::factory()->directeurDuSite($site)->for($personne)->create();
    $autre = User::factory()->create(['name' => 'Bruno Makaya']);

    $envoi = $this->post(route('admin.utilisateurs.chercher'), ['recherche' => $cherche]);
    $adresse = $envoi->headers->get('Location');
    expect($adresse)->not->toContain('heloise')->not->toContain('example.test')->not->toContain('Bégonias');
    $this->get($adresse)->assertOk()->assertSeeText('Héloïse Direction')->assertDontSeeText($autre->name)
        ->assertSee(route('admin.utilisateurs.voir', $personne));
})->with(['direction', 'heloise', 'heloise.direction@example.test', 'begonias', 'direction Bégonias']);

test('un signe de recherche se cherche tel quel, et une recherche expirée le dit', function () {
    User::factory()->create(['name' => 'Bruno Makaya']);
    $this->followingRedirects()->post(route('admin.utilisateurs.chercher'), ['recherche' => '%'])->assertOk()->assertSeeText('Personne ne correspond.')->assertDontSeeText('Bruno Makaya');
    $this->get(route('admin.utilisateurs.index', ['liste' => 'inconnue']))->assertOk()->assertSeeText('Cette recherche a expiré.');
});

test('tous les accès d’une personne tiennent sur une page, sans réponse ni document d’une école', function () {
    $personne = agentInterne('relecteur');
    $site = Campus::factory()->publiee()->create(['label' => 'Centre']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->for($personne)->create();
    $fini = SchoolMembership::factory()->gestionnaire(Campus::factory()->create())->for($personne)->create(['status' => 'retire', 'revoked_at' => now()]);
    $titre = SchoolOwnership::factory()->for($personne)->create(['evidence' => 'Pièce privée fictive']);
    $attente = SchoolInvitation::factory()->gestionnaire(Campus::factory()->publiee()->create())->create(['email' => $personne->email]);

    $page = $this->get(route('admin.utilisateurs.voir', $personne))->assertOk()
        ->assertSeeText($site->institution->name)->assertSeeText('Personne d’autre ne dirige ce lieu.')
        ->assertSeeText($titre->institution->name)->assertSeeText('Invitation · Gestionnaire de page')->assertSeeText($attente->institution->name)
        ->assertSeeText('Peut relire ce que les écoles envoient')->assertSeeText('Accès terminés (1)')->assertSeeText($fini->institution->name)
        ->assertDontSeeText('Pièce privée fictive')->assertDontSeeText($attente->verification_note ?? 'aucune note');
    expect($page->getContent())->not->toContain('gestionnaire_de_page');

    // Une seconde direction sur ce lieu : la phrase ne serait plus vraie.
    SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $this->get(route('admin.utilisateurs.voir', $personne))->assertDontSeeText('Personne d’autre ne dirige ce lieu.');
    expect($mandat->refresh()->seuleDirection())->toBeFalse();
});

test('deux écoles du même nom se distinguent par leur lieu, jusque dans la relecture', function () {
    $personne = User::factory()->create();
    $ecoles = collect(['Dolisie', 'Ouesso'])->map(function (string $ville) {
        $site = Campus::factory()->publiee()->create(['label' => null, 'neighbourhood' => null, 'district' => null, 'city' => $ville]);
        $site->institution->update(['name' => 'École des Pirogues']);

        return $site->institution;
    });
    SchoolMembership::factory()->directeurEtablissement($ecoles[0])->for($personne)->create();
    $this->get(route('admin.utilisateurs.voir', $personne))->assertSeeText('École des Pirogues · Dolisie · toute l’école');
    $this->get(route('admin.utilisateurs.index'))->assertSeeText('École des Pirogues · Dolisie · toute l’école');
    $this->get(route('admin.gouvernance.index'))->assertSeeText('École des Pirogues · Dolisie')->assertSeeText('École des Pirogues · Ouesso');

    // Rien n'est choisi d'avance : la première école de la liste ne part pas par oubli.
    $this->get(route('admin.invitations.index'))->assertSeeText('École des Pirogues · Ouesso')->assertDontSee(' selected', false);
    $champs = ['email' => 'nouveau@example.test', 'institution_id' => $ecoles[1]->id, 'role' => 'directeur', 'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Appel fictif'];
    $this->get($this->post(route('admin.invitations.store'), $champs)->headers->get('Location'))->assertOk()->assertSeeText('dirigera École des Pirogues · Ouesso · toute l’école.');
});

test('sur son propre compte, aucun geste : la page le dit, et le serveur refuse', function () {
    $this->agent->assignRole(tap(Role::Relecteur)->preparer()->value);
    $page = $this->get(route('admin.utilisateurs.voir', $this->agent))->assertOk()->assertSeeText('C’est ton propre compte.');
    foreach (['Retirer cette fonction', 'Donner une fonction', 'Suspendre l’envoi de messages'] as $geste) {
        $page->assertDontSeeText($geste);
    }
    $ici = route('admin.utilisateurs.voir', $this->agent);
    $this->from($ici)->post(route('admin.utilisateurs.dialogue', $this->agent), ['geste' => 'bloquer', 'motif' => 'Essai'])->assertRedirect($ici)->assertSessionHasErrors('compte');
    foreach (['relecteur' => 'email', 'administrateur' => 'role', 'gestionnaire_acces' => 'role'] as $role => $erreur) {
        $this->from($ici)->post(route('admin.roles.modifier'), ['email' => $this->agent->email, 'role' => $role, 'geste' => 'retirer'])->assertRedirect($ici)->assertSessionHasErrors($erreur);
    }
    expect($this->agent->refresh()->estBloqueDialogue())->toBeFalse()->and($this->agent->peutEnInterne('acces'))->toBeTrue()->and($this->agent->peutEnInterne('relire'))->toBeTrue();
});

test('une adresse inconnue rend la saisie près du champ, au lieu d’une page introuvable', function () {
    $this->from(route('admin.roles'))->followingRedirects()->post(route('admin.roles.modifier'), ['email' => 'inconnue@example.test', 'role' => 'publication', 'geste' => 'attribuer'])
        ->assertOk()->assertSee('value="inconnue@example.test"', false)->assertSee('value="publication" required checked', false)->assertSeeText('Aucun compte confirmé ne porte cette adresse.');
});

test('qui aide aux comptes ne voit ni la liste des personnes ni leurs accès', function () {
    $aide = agentInterne('assistance');
    $personne = User::factory()->create();
    $this->actingAs($aide)->withSession(preuveDeSecondFacteur($aide));
    $this->get(route('admin.utilisateurs.voir', $personne))->assertForbidden();
    $this->post(route('admin.utilisateurs.chercher'), ['recherche' => 'a'])->assertForbidden();
    expect(collect(MenuAdministration::groupe($aide, 'acces')['places'])->pluck('url')->all())->toBe([route('aide.assistance.index')]);
});
