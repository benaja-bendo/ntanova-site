<?php

use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->agent = agentInterne('gestionnaire_acces');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

function relectureDe(string $adresse, array $champs): TestResponse
{
    $envoi = test()->post($adresse, $champs)->assertSessionHasNoErrors();
    expect($envoi->headers->get('Location'))->toContain('/admin/acces/relire/');

    return test()->get($envoi->headers->get('Location'))->assertOk();
}

function remplacement(User $personne, SchoolMembership $sortant, ?string $effet = null): array
{
    return ['email' => $personne->email, 'site' => $sortant->campus_id, 'sortant' => $sortant->id, 'effet' => $effet, 'canal' => 'ecrit', 'date' => today()->toDateString(), 'note' => 'Décision fictive', 'confirmation' => '1'];
}

test('remplacer la seule direction dit qui la perd, et avec une date, que le poste peut rester vide', function () {
    $site = Campus::factory()->create();
    $sortant = SchoolMembership::factory()->directeurDuSite($site)->create();
    $entrant = User::factory()->create(['name' => 'Bénie Loemba']);
    $url = route('admin.gouvernance.nommer', $site->institution_id);

    relectureDe($url, remplacement($entrant, $sortant))
        ->assertSeeText('Remplacer '.$sortant->user->name.' à la direction ?')->assertSeeText($site->institution->name)
        ->assertSeeText('Dès que Bénie Loemba accepte')->assertSeeText($sortant->user->name.' perd cette direction')->assertDontSeeText('ce poste de direction reste vide');
    relectureDe($url, remplacement($entrant, $sortant, now()->addDays(3)->format('Y-m-d\TH:i')))
        ->assertSeeText('Si Bénie Loemba n’a pas accepté avant cette date, '.$sortant->user->name.' s’en va quand même et ce poste de direction reste vide.');

    expect($sortant->refresh()->ends_at)->toBeNull()->and($sortant->revoked_at)->toBeNull();
    $this->assertDatabaseCount('school_invitations', 0);
    Notification::assertNothingSent();
});

test('promoteur, désaccord et espace privé disent leur effet avant d’être enregistrés', function () {
    $site = Campus::factory()->create(['private_status' => 'ouvert']);
    $ecole = $site->institution;
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $personne = User::factory()->create(['name' => 'Rose Itoua']);
    relectureDe(route('admin.gouvernance.verifier', $ecole), ['email' => $personne->email, 'canal' => 'ecrit', 'date' => today()->toDateString(), 'note' => 'Écrit fictif', 'confirmation' => '1'])
        ->assertSeeText('Rose Itoua choisira qui dirige '.$ecole->name);
    $titre = SchoolOwnership::factory()->create(['institution_id' => $ecole->id, 'user_id' => $personne->id]);
    relectureDe(route('admin.gouvernance.terminer', [$ecole, $titre]), ['motif' => 'École cédée'])->assertSeeText('C’est le dernier promoteur de ce lieu');
    relectureDe(route('admin.gouvernance.ouvrir', $ecole), ['site' => $site->id, 'motif' => 'Deux personnes en poste'])
        ->assertSeeText('personne ne pourra être nommé à la direction')->assertSeeText($direction->user->name.' garde ses fonctions.');
    relectureDe(route('admin.gouvernance.espace', [$ecole, $site]), ['initial' => 'ouvert', 'statut' => 'suspendu', 'motif' => 'Demande écrite'])
        ->assertSeeText('Plus personne n’entrera')->assertSeeText('La direction de l’école aussi reste dehors.')->assertSeeText($direction->user->name);

    expect($titre->refresh()->revoked_at)->toBeNull()->and($site->refresh()->private_status)->toBe('ouvert')->and(GovernanceCase::query()->count())->toBe(0);
    $this->assertDatabaseCount('activity_log', 0);
});

test('une demande montre la personne, l’école, la preuve, la suite et qui est déjà là', function () {
    $site = Campus::factory()->publiee()->create();
    $membre = SchoolMembership::factory()->gestionnaire($site)->create();
    $demande = RepresentationRequest::factory()->create(['campus_id' => $site->id, 'role' => 'directeur', 'dialogue' => [['texte' => 'Je dirige depuis la rentrée', 'auteur' => 'Demandeur', 'le' => now()->toIso8601String()]]]);
    $url = route('admin.representation.index');

    $this->get($url)->assertOk()->assertSee('id="demande-'.$demande->id.'"', false)
        ->assertSeeTextInOrder([$demande->user->name, $site->institution->name, 'Sa preuve', 'Je dirige depuis la rentrée', 'Aucune pièce', 'Rien ne prouve encore sa fonction.', 'Ce qu’elle pourra faire', 'Dirige l’école', 'Qui a déjà un accès ici', $membre->user->name])
        ->assertSeeText('J’ai vérifié, l’inviter');

    SchoolReport::factory()->create(['author_id' => $demande->user_id, 'origin' => 'direction', 'status' => 'rattache', 'campus_id' => $site->id, 'evidence' => ['Preuve privée du relevé']]);
    $this->get($url)->assertSeeText('Cette personne a aussi déclaré l’école')->assertDontSeeText('Preuve privée du relevé');
});

test('ce qui empêche d’inviter se lit avant l’envoi, et le serveur le refuse aussi', function (string $cas, string $phrase) {
    $site = Campus::factory()->publiee()->create();
    $demande = RepresentationRequest::factory()->create(['campus_id' => $site->id, 'role' => 'directeur']);
    match ($cas) {
        'direction' => SchoolMembership::factory()->directeurDuSite($site)->create(),
        'invitation' => SchoolInvitation::factory()->directeurEtablissement($site->institution)->create(['campus_id' => $site->id]),
        'concurrente' => RepresentationRequest::factory()->create(['campus_id' => $site->id, 'role' => 'directeur']),
    };
    $this->get(route('admin.representation.index'))->assertOk()->assertSeeText($phrase)->assertDontSeeText('J’ai vérifié, l’inviter');
    $this->post(route('admin.representation.decider', $demande), ['geste' => 'inviter', 'revision' => 1, 'canal' => 'appel', 'independant' => 1, 'date' => today()->toDateString(), 'message' => 'Vérifié', 'note' => 'Appel fictif'])
        ->assertSessionHasErrors(['canal' => $phrase]);
    expect($demande->refresh()->status)->toBe('envoyee');
})->with([
    ['direction', 'Une direction est déjà en poste ici : c’est à elle d’inviter son équipe. Pour la remplacer, passe par la page des directions.'],
    ['invitation', 'Une invitation pour ce rôle attend déjà une réponse ici. Annule-la d’abord si elle ne vise pas la bonne personne.'],
    ['concurrente', 'Plusieurs personnes demandent ce rôle ici. Vérifie chacune, puis refuse celles que tu écartes avant d’inviter.'],
]);

test('la liste des écoles dit qui dirige, et commence par un désaccord', function () {
    $dirigee = SchoolMembership::factory()->directeurDuSite(Campus::factory()->create())->create();
    $dirigee->institution->update(['name' => 'Aaa École dirigée']);
    $cas = GovernanceCase::factory()->create();
    $cas->institution->update(['name' => 'Zzz École disputée']);
    $this->get(route('admin.gouvernance.index'))->assertOk()
        ->assertSeeTextInOrder(['Zzz École disputée', 'Désaccord ouvert', 'Personne n’a encore été nommé', 'Aaa École dirigée', 'Direction : '.$dirigee->user->name]);
});
