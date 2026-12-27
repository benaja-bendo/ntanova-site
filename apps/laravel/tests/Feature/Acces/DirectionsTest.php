<?php

use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Enseignement;
use Dom\HTMLDocument;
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
        ->assertSeeText('Si Bénie Loemba n’a pas répondu avant cette date, '.$sortant->user->name.' s’en va quand même et ce poste de direction reste vide.')->assertDontSeeText('inviter de nouveau');
    // L'invitation finit avant la date : le dernier jour pour accepter se lit, et la suite aussi.
    relectureDe($url, remplacement($entrant, $sortant, now()->addDays(40)->format('Y-m-d\TH:i')))
        ->assertSeeText('Bénie Loemba peut accepter jusqu’au '.Enseignement::date(now()->addDays(14)->timezone('Africa/Brazzaville')))->assertSeeText('tu pourras inviter de nouveau')
        ->assertSeeText('Si personne n’a accepté avant cette date, '.$sortant->user->name.' s’en va quand même');

    expect($sortant->refresh()->ends_at)->toBeNull()->and($sortant->revoked_at)->toBeNull();
    $this->assertDatabaseCount('school_invitations', 0);
    Notification::assertNothingSent();
});

test('le promoteur lit lui aussi ce que sa désignation change, avant qu’elle parte', function () {
    $site = Campus::factory()->create();
    $sortant = SchoolMembership::factory()->directeurDuSite($site)->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $site->institution_id]);
    $entrant = User::factory()->create(['name' => 'Bénie Loemba']);
    $url = route('promoteur.nommer', $titre);
    $champs = ['formulaire' => 'nommer-'.$site->id, ...remplacement($entrant, $sortant)];
    $depuis = route('promoteur.voir', $titre);
    $this->actingAs($titre->user)->get($depuis)->assertOk()->assertSeeText('Relire avant d’inviter');

    $envoi = $this->from($depuis)->post($url, $champs)->assertSessionHasNoErrors();
    $relire = $envoi->headers->get('Location');
    expect($relire)->toStartWith($depuis.'/relire/');
    $page = $this->get($relire)->assertOk()->assertSeeText('Remplacer '.$sortant->user->name.' à la direction ?')->assertSeeText($entrant->email)
        ->assertSeeText($sortant->user->name.' perd cette direction')->assertSeeText('Confirmer et inviter')->assertSee('href="'.$depuis.'"', false)
        // Le nom du compte derrière une adresse ne se lit pas : le promoteur n'a que l'adresse qu'il a écrite.
        ->assertDontSeeText('Bénie Loemba')->assertDontSeeText('aucun compte')->assertDontSeeText($sortant->user->email);
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);
    $this->assertDatabaseCount('school_invitations', 0);
    Notification::assertNothingSent();

    // Une date plus lointaine que l'invitation : la suite se dit, et on vouvoie.
    $loin = $this->from($depuis)->post($url, ['effet' => now()->addDays(40)->format('Y-m-d\TH:i')] + $champs)->headers->get('Location');
    $this->get($loin)->assertOk()->assertSeeText('vous pourrez inviter de nouveau')->assertDontSeeText('tu pourras');

    // « Modifier » rend la saisie ; une autre personne n'ouvre pas la page, et ne confirme rien.
    $this->post($url, ['relecture' => $lu[1], 'modifier' => '1'])->assertRedirect($depuis.'#saisie');
    $this->get($depuis)->assertOk()->assertSee('Décision fictive</textarea>', false);
    $voisin = SchoolOwnership::factory()->create();
    $this->actingAs($voisin->user)->get($relire)->assertNotFound();
    $this->post($url, ['relecture' => $lu[1]])->assertSessionHasErrors('relecture');
    $this->assertDatabaseCount('school_invitations', 0);

    // Ce qui a changé entre-temps se relit, au « vous ».
    $nom = $sortant->user->name;
    $sortant->user->forceFill(['name' => 'Rose Itoua'])->save();
    $encore = $this->actingAs($titre->user)->post($url, ['relecture' => $lu[1]])->headers->get('Location');
    $page = $this->get($encore)->assertOk()->assertSeeText('Ça a changé depuis votre dernière lecture. Relisez avant de confirmer.')->assertSeeText('Rose Itoua')->assertDontSeeText($nom);
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);
    $this->assertDatabaseCount('school_invitations', 0);
    $relire = $encore;

    $this->post($url, ['relecture' => $lu[1]])->assertRedirect($depuis)->assertSessionHasNoErrors()->assertSessionHas('status');
    $this->assertDatabaseCount('school_invitations', 1);
    // Déjà servie : on revient à sa page, vouvoyé, sans deuxième invitation.
    $this->get($relire)->assertRedirect($depuis);
    $this->get($depuis)->assertOk()->assertSeeText('Regardez où en est cette direction avant de recommencer.')->assertDontSeeText('Regarde où');
    $this->assertDatabaseCount('school_invitations', 1);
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
        ->assertSeeText('Plus personne n’entrera dans l’espace privé de cette école')->assertSeeText('La direction de l’école aussi reste dehors.')->assertSeeText($direction->user->name);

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

test('chaque lieu dit qui le dirige avant ce qui manque, et la direction de toute l’école est dite facultative', function () {
    $ecole = Campus::factory()->create(['label' => 'Moungali', 'private_status' => 'ouvert'])->institution;
    [$ouvert] = $ecole->campuses;
    $sans = Campus::factory()->for($ecole)->create(['label' => 'Bacongo', 'private_status' => 'suspendu']);
    $direction = SchoolMembership::factory()->directeurDuSite($ouvert)->create();
    $page = $this->get(route('admin.gouvernance.voir', $ecole))->assertOk();
    $page->assertSeeInOrder(['id="direction-'.$ouvert->id.'"', 'id="direction-ecole"', 'id="direction-'.$sans->id.'"'], false)
        ->assertSeeText('Personne ne dirige toute l’école. C’est facultatif : chaque lieu peut avoir sa propre direction.');

    // L'état se lit ; le pli, lui, porte le nom de son geste.
    $lus = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $prive = fn (string $quoi) => array_map(fn ($un): string => trim(preg_replace('/\s+/u', ' ', $un->textContent)), iterator_to_array($lus->querySelectorAll('[aria-labelledby="titre-prive"] '.$quoi)));
    expect($prive('summary'))->toBe(['Ouvrir l’espace privé', 'Suspendre l’espace privé'])
        ->and(implode(' | ', $prive('article')))->toContain('Suspendu', 'Ouvert');

    // Un poste pour toute l'école passe devant dès que quelqu'un l'occupe.
    SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $this->get(route('admin.gouvernance.voir', $ecole))->assertSeeInOrder(['id="direction-ecole"', 'id="direction-'.$ouvert->id.'"', 'id="direction-'.$sans->id.'"'], false)
        ->assertDontSeeText('C’est facultatif');
});

test('un espace privé suspendu dit pourquoi personne ne peut être nommé, et que personne n’entre', function () {
    $ecole = Campus::factory()->create(['label' => 'Moungali', 'private_status' => 'suspendu'])->institution;
    [$ferme] = $ecole->campuses;
    $ouvert = Campus::factory()->for($ecole)->create(['label' => 'Bacongo', 'private_status' => 'ouvert']);
    foreach ([$ferme, $ouvert] as $site) {
        SchoolMembership::factory()->directeurDuSite($site)->create();
    }
    $general = SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $lire = function () use ($ecole): array {
        $page = HTMLDocument::createFromString($this->get(route('admin.gouvernance.voir', $ecole))->assertOk()->getContent(), LIBXML_NOERROR);
        $texte = fn ($un): string => trim(preg_replace('/\s+/u', ' ', $un?->textContent ?? ''));

        return [fn (string $id): string => $texte($page->querySelector('#direction-'.$id)), array_map($texte, iterator_to_array($page->querySelectorAll('.lignes-relais li')))];
    };
    [$direction, $acces] = $lire();
    $phrase = 'L’espace privé est suspendu : personne n’y entre pour le moment, et personne ne peut y être nommé.';
    expect($direction($ferme->id))->toContain($phrase)->not->toContain('Remplacer')
        ->and($direction($ouvert->id))->toContain('Remplacer')->not->toContain('suspendu')
        ->and(array_values(array_filter($acces, fn (string $ligne): bool => str_contains($ligne, 'n’entre pas pour le moment'))))->toHaveCount(1)
        ->and(implode(' ', $acces))->toContain('Moungali');

    // Une direction de toute l'école n'entre plus nulle part quand tous les lieux sont fermés.
    $ouvert->forceFill(['private_status' => 'suspendu'])->save();
    expect(implode(' ', $lire()[1]))->not->toContain('Actif ·')->and(substr_count(implode(' ', $lire()[1]), 'n’entre pas pour le moment'))->toBe(3)
        ->and($general->refresh()->etatLisible())->toBe('Actif');
});

test('« de » s’élide devant un nom qui commence par une voyelle, et le refus parle d’une seule chose à la fois', function () {
    expect(array_map(Enseignement::de(...), ['Alix', 'Émile Itoua', 'Yves', 'Yoka', 'Hélène', 'Bénie', 'œuvre', '']))
        ->toBe(['d’Alix', 'd’Émile Itoua', 'd’Yves', 'de Yoka', 'de Hélène', 'de Bénie', 'd’œuvre', 'de ']);
    $demande = RepresentationRequest::factory()->for(User::factory()->create(['name' => 'Alix Ngoma']))->create();
    relectureDe(route('admin.representation.decider', $demande), ['geste' => 'refuser', 'revision' => 1, 'message' => 'Fonction non confirmée'])
        ->assertSeeText('Refuser la demande d’Alix Ngoma ?')->assertSeeText('par cette demande, qui sera close.')->assertSeeText('Alix Ngoma pourra faire une nouvelle demande.')->assertDontSeeText('elle sera close');
});
