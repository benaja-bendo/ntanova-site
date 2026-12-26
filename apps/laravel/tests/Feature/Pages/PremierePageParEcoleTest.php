<?php

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\NiveauDePage;
use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\ReponsesDesEcoles;
use App\Actions\Rubriques\MasquerPhoto;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\CorrectionAConfirmer;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * Une école qui a un compte et dont la page n'est pas en ligne : NTanova prépare la page entière, l'école la lit et dit oui,
 * puis la personne qui l'a préparée la publie. Une école sans compte garde le parcours d'avant.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->create(['city' => 'Brazzaville', 'landmark' => null]);
    $this->site->institution->update(['name' => 'École fictive du Fleuve', 'kind' => 'privee']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->directrice = $this->mandat->user;
    $this->fondateur = agentInterne('fondateur');
    $this->collegue = agentInterne('administrateur');
    $this->repere = 'Portail bleu, face à la pharmacie';

    $this->ntanova = fn (?User $agent = null) => $this->actingAs($agent ?? $this->fondateur)->withSession(preuveDeSecondFacteur($agent ?? $this->fondateur));
    $this->ecran = fn (?User $agent = null): TestResponse => ($this->ntanova)($agent)->get(route('admin.catalogue.publier.voir', $this->site))->assertOk();
    $this->rubrique = fn (string $repere, ?User $agent = null): CampusSectionProposal => app(ProposerRubrique::class)
        ->enregistrer($agent ?? $this->fondateur, $this->site->id, 'localisation', null, ['city' => 'Brazzaville', 'landmark' => $repere, 'source_reference' => 'Appel privé du 20 décembre']);
    $this->preparer = function (?User $agent = null, ?User $auteur = null): CampusPublicationProposal {
        $rubrique = ($this->rubrique)($this->repere, $auteur ?? $agent);
        ($this->ntanova)($agent)->post(route('admin.catalogue.publier.preparer', $this->site), [
            'source_origin' => 'relais', 'source_label' => 'Relevé secret REL-1', 'scope_note' => 'Page entière', 'reason' => 'Motif interne à garder', 'propositions' => [$rubrique->id],
        ])->assertSessionHasNoErrors();

        return CampusPublicationProposal::query()->latest('id')->where('status', 'preparee')->firstOrFail();
    };
    $this->envoyer = fn (CampusPublicationProposal $page, ?User $agent = null): TestResponse => ($this->ntanova)($agent)
        ->post(route('admin.catalogue.publier.envoyer', [$this->site, $page]), ['revision' => $page->fresh()->revision]);
    $this->envoyee = function (?User $agent = null, ?User $auteur = null): CampusPublicationProposal {
        $page = ($this->preparer)($agent, $auteur);
        ($this->envoyer)($page, $agent)->assertSessionHasNoErrors()->assertRedirect();

        return $page->refresh();
    };
    $this->maPage = fn (?SchoolMembership $mandat = null): string => $this->site->fresh()->public_number
        ? route('ecole.page.hub', $this->site->fresh()->public_number) : route('ecole.ma-page', [$mandat ?? $this->mandat, $this->site]);
    $this->repondre = fn (CampusPublicationProposal $page, string $geste = 'confirmer', array $champs = [], ?SchoolMembership $mandat = null): TestResponse => $this
        ->actingAs(($mandat ?? $this->mandat)->user)->from(($this->maPage)($mandat))
        ->post(route('ecole.ma-page.proposee.repondre', [$mandat ?? $this->mandat, $this->site, $page]), $champs + ['geste' => $geste, 'revision' => $page->fresh()->revision]);
    $this->publier = fn (CampusPublicationProposal $page, ?User $agent = null): TestResponse => ($this->ntanova)($agent)
        ->from(route('admin.catalogue.publier.voir', $this->site))
        ->post(route('admin.catalogue.publier.decider', [$this->site, $page]), ['revision' => $page->fresh()->revision, 'confirmer' => '1']);
    $this->filtres = fn (?User $agent = null): array => array_filter(app(DemandesATraiter::class)
        ->lire($agent ?? $this->fondateur, ($agent ?? $this->fondateur)->gestesInternes(), site: $this->site)['nombres']);
});

test('jamais publiée : l’école lit la page entière, dit oui, et la personne qui l’a préparée la publie seule', function () {
    $page = ($this->preparer)();
    ($this->ecran)()->assertSeeText('Envoyer à l’école')->assertDontSeeText('Publier cette page');
    ($this->publier)($page)->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);

    ($this->envoyer)($page)->assertRedirect(route('admin.catalogue.publier.voir', $this->site))->assertSessionHas('status', 'C’est envoyé à l’école. Rien n’est en ligne tant qu’elle n’a pas confirmé.');
    expect($page->refresh()->status)->toBe('a_confirmer')->and($page->confirmation_due_at->toDateString())->toBe(now()->addDays(30)->toDateString());
    ($this->ecran)()->assertSeeText('L’école lit cette page')->assertDontSeeText('Publier cette page');
    ($this->publier)($page)->assertSessionHasErrors();

    // L'école la trouve sur son accueil, puis la lit comme une famille : ni source, ni motif, ni nom d'agent.
    $this->actingAs($this->directrice)->get(route('ecole.espace', $this->mandat))->assertOk()
        ->assertSeeTextInOrder(['À confirmer', 'Lire votre page et répondre'])->assertSee(($this->maPage)());
    $lue = $this->get(($this->maPage)())->assertOk()
        ->assertSeeTextInOrder(['pas encore en ligne', 'École fictive du Fleuve', $this->repere, 'Oui, cette page peut paraître'])
        ->assertDontSeeText('Relevé secret')->assertDontSeeText('Motif interne')->assertDontSeeText('Appel privé')->assertDontSee($this->fondateur->name)->assertDontSee($this->fondateur->email);
    expect($this->site->refresh()->landmark)->toBeNull()->and($this->site->publication)->toBe(Publication::Brouillon)->and($this->site->public_number)->toBeNull();

    ($this->repondre)($page)->assertRedirect(($this->maPage)())->assertSessionHas('status', 'Merci, c’est confirmé. NTanova va mettre votre page en ligne. Vous verrez ici quand ce sera fait.');
    expect($page->refresh()->only(['status', 'confirmed_by', 'membership_id', 'membership_revision', 'decided_by', 'founder_exception']))->toBe([
        'status' => 'confirmee', 'confirmed_by' => $this->directrice->id, 'membership_id' => $this->mandat->id,
        'membership_revision' => $this->mandat->revision, 'decided_by' => null, 'founder_exception' => false,
    ])->and($this->site->refresh()->publication)->toBe(Publication::Brouillon);
    $this->get(($this->maPage)())->assertOk()->assertSeeText('Vous avez confirmé')->assertSeeText('pas encore en ligne')->assertDontSeeText('Oui, cette page peut paraître');

    ($this->ecran)()->assertSeeText('L’école a confirmé')->assertSeeText('Publier cette page')->assertDontSeeText('autre personne');
    ($this->publier)($page)->assertSessionHasNoErrors();
    $this->site->refresh();
    expect($this->site->publication)->toBe(Publication::Publiee)->and($this->site->landmark)->toBe($this->repere)
        ->and($page->refresh()->only(['status', 'published_by', 'founder_exception']))->toBe(['status' => 'publiee', 'published_by' => $this->fondateur->id, 'founder_exception' => false])
        // Ce oui n'est pas « Page confirmée » : le niveau de la page reste celui d'une page que l'école n'a pas confirmée en ligne.
        ->and(app(NiveauDePage::class)->de($this->site)->tenue())->toBeFalse();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText($this->repere);
    ($this->ntanova)()->get(route('admin.historique', ['site' => $this->site->id, 'circuit' => 'premiere']))->assertOk()->assertSeeText('(NTanova) a préparé la page.')->assertSeeText('(école) a confirmé.')->assertDontSeeText('sans deuxième personne');
});

test('retirée puis reprise : l’école confirme son retour, avec le même numéro', function () {
    $this->site->forceFill(['public_number' => 700450, 'public_slug' => 'fleuve', 'publication' => Publication::Publiee])->save();
    app(ChangerPublication::class)->handle($this->fondateur, $this->site->id, $this->site->fresh()->page_version, 'Erreur à corriger', true);
    app(ChangerPublication::class)->handle($this->fondateur, $this->site->id, $this->site->fresh()->page_version, 'On reprend', false);

    $page = ($this->envoyee)();
    $this->actingAs($this->directrice)->get(route('ecole.page.espace', 700450))->assertOk()->assertSeeText('Lire votre page et répondre')->assertSee(route('ecole.page.hub', 700450));
    $this->get(route('ecole.page.hub', 700450))->assertOk()->assertSeeText($this->repere)->assertDontSeeText('On reprend');
    $this->post(route('ecole.page.proposee.repondre', [700450, $page]), ['geste' => 'confirmer', 'revision' => $page->revision])->assertSessionHasNoErrors()->assertRedirect(route('ecole.page.hub', 700450));
    ($this->publier)($page)->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee)->and($this->site->public_number)->toBe(700450);
});

test('sans compte, rien ne change : pas d’envoi, et le fondateur publie seul en deux gestes', function () {
    $this->mandat->delete();
    $page = ($this->preparer)();
    ($this->ecran)()->assertDontSeeText('Envoyer à l’école')->assertSeeText('Publier cette page');
    ($this->envoyer)($page)->assertSessionHasErrors('representation');
    expect($page->refresh()->status)->toBe('preparee');
    ($this->publier)($page)->assertSessionHasNoErrors();
    expect($page->refresh()->only(['status', 'founder_exception', 'confirmation_due_at']))->toBe(['status' => 'publiee', 'founder_exception' => true, 'confirmation_due_at' => null]);
});

test('compte suspendu : personne ne peut répondre, l’envoi est refusé et l’écran dit qui peut agir', function () {
    $this->mandat->forceFill(['status' => StatutMandat::Suspendu])->save();
    $page = ($this->preparer)();
    ($this->ecran)()->assertDontSee(route('admin.catalogue.publier.envoyer', [$this->site, $page]))->assertSeeText('Personne dans cette école ne peut confirmer sa page aujourd’hui');
    ($this->envoyer)($page)->assertSessionHasErrors('representation');
    ($this->publier)($page)->assertSessionHasErrors();
    expect($page->refresh()->status)->toBe('preparee')->and($this->site->refresh()->publication)->toBe(Publication::Brouillon);
});

test('l’accès de la personne qui a confirmé change ensuite : son oui ne suffit plus', function (Closure $changer) {
    $page = ($this->envoyee)();
    ($this->repondre)($page)->assertSessionHasNoErrors();
    $changer($this);
    ($this->ntanova)()->get(route('admin.catalogue.site', $this->site))->assertOk()->assertSeeText('À préparer de nouveau')->assertDontSeeText('Relire et publier');
    ($this->ecran)()->assertDontSeeText('Publier cette page')->assertSeeText('n’a plus le même accès');
    ($this->publier)($page)->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);
})->with([
    'suspendu' => fn ($test) => $test->mandat->fresh()->forceFill(['status' => StatutMandat::Suspendu, 'revision' => $test->mandat->fresh()->revision + 1])->save(),
    'terminé' => fn ($test) => $test->mandat->fresh()->forceFill(['ends_at' => now()->subMinute()])->save(),
]);

test('seule la direction de cette école répond : ni un gestionnaire, ni une autre école, ni un compte suspendu, ni NTanova', function () {
    $page = ($this->envoyee)();
    $gestionnaire = SchoolMembership::factory()->gestionnaire($this->site)->create();
    ($this->repondre)($page, mandat: $gestionnaire)->assertForbidden();
    $this->actingAs($gestionnaire->user)->get(($this->maPage)($gestionnaire))->assertOk()->assertSeeText($this->repere)
        ->assertDontSeeText('Oui, cette page peut paraître')->assertSeeText('La direction de l’école, ou la personne responsable de sa page, doit répondre');

    $autre = SchoolMembership::factory()->directeurDuSite(Campus::factory()->create())->create();
    ($this->repondre)($page, mandat: $autre)->assertNotFound();
    $this->actingAs($autre->user)->get(($this->maPage)($autre))->assertNotFound();

    $suspendu = SchoolMembership::factory()->gestionnaire($this->site)->suspendu()->create();
    ($this->repondre)($page, mandat: $suspendu)->assertNotFound();
    $this->actingAs($this->fondateur)->post(route('ecole.ma-page.proposee.repondre', [$this->mandat, $this->site, $page]), ['geste' => 'confirmer', 'revision' => 2])->assertNotFound();
    expect($page->refresh()->status)->toBe('a_confirmer')->and($page->confirmed_by)->toBeNull();
});

test('la personne qui a préparé la page ne peut pas aussi dire oui au nom de l’école', function () {
    $double = SchoolMembership::factory()->gestionnaire($this->site)->create(['user_id' => $this->fondateur->id, 'role' => RoleEcole::ResponsableDePage]);
    $page = ($this->envoyee)();
    ($this->repondre)($page, mandat: $double)->assertForbidden();
    expect($page->refresh()->status)->toBe('a_confirmer');
});

test('l’école refuse avec sa raison : rien ne paraît, et NTanova la lit', function () {
    $page = ($this->envoyee)();
    ($this->repondre)($page, 'refuser', ['message' => '  '])->assertSessionHasErrors('message');
    expect($page->refresh()->status)->toBe('a_confirmer');
    ($this->repondre)($page, 'refuser', ['message' => 'Le portail est vert.'])->assertSessionHas('status', 'Merci. Rien ne paraît. NTanova a reçu votre raison.');
    expect($page->refresh()->status)->toBe('refusee');
    $this->actingAs($this->directrice)->get(($this->maPage)())->assertOk()->assertSeeText('Vous avez refusé')->assertSeeText('Le portail est vert.');
    ($this->publier)($page)->assertSessionHasErrors(['demande' => 'L’école a refusé cette page. Rien n’a été publié.']);
    ($this->ecran)()->assertSeeTextInOrder(['L’école a refusé', 'Le portail est vert.']);
    expect(app(ReponsesDesEcoles::class)->pourSite($this->site, true)['reponses'][0])->toMatchArray(['etat' => 'Refusée par l’école', 'raison' => 'Le portail est vert.']);
});

test('l’école change d’avis avant la publication : son oui est retiré', function () {
    $page = ($this->envoyee)();
    ($this->repondre)($page)->assertSessionHasNoErrors();
    $vue = $page->refresh()->revision;
    ($this->repondre)($page, 'annuler')->assertSessionHasNoErrors();
    expect($page->refresh()->only(['status', 'confirmed_by', 'membership_id']))->toBe(['status' => 'refusee', 'confirmed_by' => null, 'membership_id' => null]);
    // Un écran de NTanova resté ouvert depuis le oui.
    ($this->ntanova)()->post(route('admin.catalogue.publier.decider', [$this->site, $page]), ['revision' => $vue, 'confirmer' => '1'])
        ->assertSessionHasErrors(['demande' => 'L’école a retiré son accord. Rien n’a été publié.']);
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon)
        ->and($page->etat())->toBe('Accord retiré par l’école')->and($page->etat(true))->toBe('Accord retiré');

    // Personne ne lit une raison que l'école n'a pas écrite.
    $this->actingAs($this->directrice)->get(($this->maPage)())->assertOk()->assertSeeText('Vous avez retiré votre accord le ')
        ->assertDontSeeText('Vous avez refusé')->assertDontSeeText('Votre raison')->assertDontSeeText('avait confirmé');
    ($this->ecran)()->assertSeeText('L’école a retiré son accord le ')->assertDontSeeText('L’école a refusé')->assertDontSeeText('Sa raison')->assertDontSeeText('avait confirmé');
    foreach ([route('admin.catalogue.site', $this->site), route('admin')] as $ecran) {
        ($this->ntanova)()->get($ecran)->assertOk()->assertSeeText('L’école a retiré son accord le ')->assertDontSeeText('Sa raison')->assertDontSeeText('avait confirmé')
            ->assertSeeText('Accord retiré par l’école')->assertDontSeeText('Refusée par l’école');
    }
});

test('un refus dit la suite dans le dossier, puis s’efface dès qu’une version plus récente existe', function () {
    $dossier = fn (): TestResponse => ($this->ntanova)()->get(route('admin.catalogue.site', $this->site))->assertOk();
    $refus = fn (): array => [app(ReponsesDesEcoles::class)->pourSite($this->site->fresh(), true)['reponses'], app(ReponsesDesEcoles::class)->lire()['reponses']];
    $page = ($this->envoyee)();
    ($this->repondre)($page, 'refuser', ['message' => 'Le portail est vert.'])->assertSessionHasNoErrors();
    // Depuis l'accueil, le lien ouvre le dossier, où un seul bouton dit la suite.
    ($this->ntanova)()->get(route('admin'))->assertOk()->assertSee(route('admin.catalogue.site', $this->site).'#titre-chez-ecole')
        ->assertDontSee(route('admin.historique', ['site' => $this->site->id, 'statut' => 'refusee']));
    $dossier()->assertSeeTextInOrder(['Refusée par l’école', 'Le portail est vert.', 'Corrige, puis prépare la page de nouveau.', 'Préparer la page de nouveau'])
        ->assertSee('id="titre-chez-ecole"', false)->assertDontSeeText('Préparer la première publication')->assertSeeText('La suite est plus bas, avec la réponse de l’école.');
    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, CampusSectionProposal::sole()->id, null, ['geste' => 'annuler', 'revision' => 1]);
    $dossier()->assertSeeTextInOrder(['La réponse de l’école et la suite sont juste dessous.', 'Préparer la page de nouveau'])->assertDontSeeText('Préparer la première publication');
    expect($refus()[0])->toHaveCount(1)->and($refus()[1])->toHaveCount(1);

    $this->travel(1)->minutes();
    $this->repere = 'Portail vert, face à la pharmacie';
    $suivante = ($this->preparer)();
    expect($refus())->toBe([[], []]);
    // La réponse n'attend plus rien ; sa raison reste dans l'historique de l'école.
    $dossier()->assertDontSeeText('L’école t’a répondu')->assertSeeText('Pourquoi : Le portail est vert.');
    ($this->envoyer)($suivante)->assertSessionHasNoErrors();
    ($this->repondre)($suivante)->assertSessionHasNoErrors();
    expect($refus())->toBe([[], []]);
    ($this->publier)($suivante)->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee)->and($refus())->toBe([[], []]);
});

test('la page à confirmer ne montre pas les notes de l’aperçu', function () {
    ($this->envoyee)();
    $this->actingAs($this->directrice)->get(($this->maPage)())->assertOk()->assertSee('data-page-proposee', false)
        ->assertDontSeeText('Premier bouton en haut de la page')->assertDontSeeText('Téléphone affiché');
});

test('la page change après le oui : il ne vaut plus, elle est préparée de nouveau et relue', function (Closure $changer) {
    $page = ($this->envoyee)();
    ($this->repondre)($page)->assertSessionHasNoErrors();
    expect(($this->filtres)())->toBe(['tout' => 1, 'publier' => 1]);
    $this->travel(1)->minutes();
    $changer($this);

    ($this->ecran)()->assertSeeText('La page a changé depuis')->assertDontSeeText('Publier cette page')
        ->assertSeeTextInOrder(['Préparations précédentes', 'Dépassée'])->assertDontSeeText('Confirmée par l’école, à publier');
    ($this->publier)($page)->assertSessionHasErrors();
    ($this->publier)($page, $this->collegue)->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon)
        ->and(($this->filtres)())->toHaveKey('relire')->not->toHaveKey('publier');
    $this->actingAs($this->directrice)->get(($this->maPage)())->assertOk()->assertSeeText('NTanova a changé cette page')->assertDontSeeText('Oui, cette page peut paraître');
})->with([
    'une rubrique de plus' => fn ($test) => ($test->rubrique)('Portail rouge'),
    'une rubrique retenue reprise' => fn ($test) => app(SuivreRubrique::class)->agir($test->fondateur, $test->site->id, CampusSectionProposal::sole()->id, null, ['geste' => 'annuler', 'revision' => 1]),
    'le nom de l’établissement' => fn ($test) => $test->site->institution->update(['name' => 'Autre nom']),
]);

test('la page change avant la réponse : l’école ne peut plus confirmer l’ancienne, et NTanova doit la préparer de nouveau', function () {
    $page = ($this->envoyee)();
    expect(($this->filtres)())->toBe([]);
    $this->travel(1)->minutes();
    ($this->rubrique)('Portail rouge');
    ($this->repondre)($page)->assertSessionHasErrors('demande');
    expect($page->refresh()->status)->toBe('a_confirmer')->and(($this->filtres)())->toHaveKey('relire');

    // Préparée de nouveau, l'ancienne demande se ferme, et l'école lit la nouvelle.
    $nouvelle = ($this->envoyee)();
    expect($page->refresh()->status)->toBe('remplacee')->and($nouvelle->id)->not->toBe($page->id);
    ($this->repondre)($page)->assertSessionHasErrors('demande');
    ($this->repondre)($nouvelle)->assertSessionHasNoErrors();
    expect($nouvelle->refresh()->status)->toBe('confirmee');
});

test('un désaccord ouvert ferme ce chemin, avant l’envoi comme après le oui', function () {
    $page = ($this->envoyee)();
    ($this->repondre)($page)->assertSessionHasNoErrors();
    GovernanceCase::query()->forceCreate(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'opened_by' => $this->collegue->id, 'reason' => 'Deux directions']);
    ($this->ecran)()->assertSeeText('Un désaccord est ouvert')->assertDontSeeText('Publier cette page');
    ($this->publier)($page)->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);

    $suivante = ($this->preparer)();
    ($this->ecran)()->assertDontSee(route('admin.catalogue.publier.envoyer', [$this->site, $suivante]));
    ($this->envoyer)($suivante)->assertSessionHasErrors('representation');
    expect($suivante->refresh()->status)->toBe('preparee');
});

test('deux personnes de NTanova publient toujours sans attendre l’école', function (bool $envoyee) {
    $page = $envoyee ? ($this->envoyee)() : ($this->preparer)();
    ($this->ecran)($this->collegue)->assertSeeText('Publier cette page');
    ($this->publier)($page, $this->collegue)->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee)
        ->and($page->refresh()->only(['status', 'published_by', 'confirmed_by', 'founder_exception']))->toBe(['status' => 'publiee', 'published_by' => $this->collegue->id, 'confirmed_by' => null, 'founder_exception' => false]);
})->with(['avant l’envoi' => false, 'pendant que l’école lit' => true]);

test('la personne qui a écrit une rubrique de la page n’est pas la deuxième personne : l’écran et l’action le disent pareil', function () {
    $page = ($this->preparer)($this->fondateur, $this->collegue);
    ($this->ecran)($this->collegue)->assertDontSeeText('Publier cette page')->assertSeeText('Tu as écrit une partie de cette page');
    ($this->publier)($page, $this->collegue)->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);
    ($this->ecran)(agentInterne('administrateur'))->assertSeeText('Publier cette page');
});

test('qui n’a pas le droit de publier lit ce qui lui manque, pas « une autre personne »', function () {
    $page = ($this->preparer)();
    $decideur = agentInterne('decideur');
    ($this->ecran)($decideur)->assertDontSeeText('Publier cette page')->assertSeeText('Il te manque le droit de publier');
    ($this->publier)($page, $decideur)->assertForbidden();
    expect(app(DemandesATraiter::class)->lire($decideur, $decideur->gestesInternes(), site: $this->site)['lignes'][0]->empechement)->not->toBe('Une autre personne doit publier.');
});

test('retirer la page ferme la demande envoyée à l’école, qui n’a plus rien à confirmer', function () {
    $page = ($this->envoyee)();
    app(ChangerPublication::class)->handle($this->fondateur, $this->site->id, $this->site->fresh()->page_version, 'Doublon', true);
    expect($page->refresh()->status)->toBe('retiree')->and($page->etat())->toBe('Annulée par NTanova')
        ->and(app(ReponsesDesEcoles::class)->lire()['attente'])->toBe([]);
    app(ChangerPublication::class)->handle($this->fondateur, $this->site->id, $this->site->fresh()->page_version, 'On reprend', false);
    $this->actingAs($this->directrice)->get(route('ecole.espace', $this->mandat))->assertOk()->assertDontSeeText('Lire votre page et répondre');
    ($this->repondre)($page)->assertSessionHasErrors('demande');
});

test('sans réponse après 30 jours, la demande se ferme et rien ne paraît', function () {
    $page = ($this->envoyee)();
    $this->travel(30)->days();
    ($this->repondre)($page)->assertSessionHasErrors('demande');
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($page->refresh()->status)->toBe('sans_reponse')->and($this->site->refresh()->publication)->toBe(Publication::Brouillon);
    ($this->ecran)()->assertSeeText('L’école n’a pas répondu');
});

test('l’accueil et le dossier disent chez qui est la page', function () {
    $page = ($this->preparer)();
    // La rubrique et la page qui la contient ; envoyée, la page emporte sa rubrique.
    expect(($this->filtres)())->toBe(['tout' => 2, 'relire' => 2]);
    ($this->envoyer)($page);
    expect(($this->filtres)())->toBe([])
        ->and(app(ReponsesDesEcoles::class)->lire()['attente'])->toHaveCount(1)
        ->and(app(ReponsesDesEcoles::class)->pourSite($this->site, true)['attente'][0])->toMatchArray(['etat' => 'À confirmer par l’école', 'titre' => 'La page entière, avant sa mise en ligne']);
    ($this->ntanova)()->get(route('admin.catalogue.site', $this->site))->assertOk()->assertSeeText('L’école lit sa page')->assertDontSeeText('autre personne de NTanova')
        ->assertSeeText('Changement chez l’école')->assertDontSeeText('Changement en attente')->assertSeeText('C’est à l’école de répondre à une demande en cours')->assertDontSeeText('décide-la avant');
    ($this->repondre)($page);
    expect(($this->filtres)())->toBe(['tout' => 1, 'publier' => 1])->and(app(ReponsesDesEcoles::class)->lire()['attente'])->toBe([]);
    // La liste et le dossier proposent le geste que l'écran acceptera, sans réclamer personne d'autre.
    foreach ([route('admin', ['demande' => 'premiere.'.$page->id]), route('admin.catalogue.site', $this->site)] as $adresse) {
        ($this->ntanova)()->get($adresse)->assertOk()->assertSeeText('L’école a confirmé cette page. Tu peux la publier.')->assertSeeText('Relire et publier')->assertDontSeeText('doit la publier');
    }
    // Un administrateur qui n'a rien écrit peut aussi la publier ; qui n'a pas ce droit lit ce qui lui manque.
    ($this->ntanova)($this->collegue)->get(route('admin', ['demande' => 'premiere.'.$page->id]))->assertOk()->assertSeeText('Relire la page')->assertDontSeeText('doit la publier');
});

test('le courriel dit seulement de venir lire : ni source, ni contenu, et rien si la demande est déjà close', function () {
    $page = ($this->envoyee)();
    Notification::assertSentToTimes($this->directrice, CorrectionAConfirmer::class, 1);
    Notification::assertNotSentTo($this->fondateur, CorrectionAConfirmer::class);
    $courriel = Notification::sent($this->directrice, CorrectionAConfirmer::class)->first();
    $texte = json_encode($courriel->toMail($this->directrice)->toArray(), JSON_UNESCAPED_UNICODE);
    expect($texte)->toContain('Votre page est prête')->not->toContain($this->repere)->not->toContain('Relevé secret')->not->toContain('Motif interne')->not->toContain($this->fondateur->name)
        ->and($courriel->shouldSend($this->directrice, 'mail'))->toBeTrue();
    ($this->repondre)($page);
    expect($courriel->shouldSend($this->directrice, 'mail'))->toBeFalse();
});

test('une page qui a déjà paru se prépare pour son retour en ligne, pas pour une « première publication »', function () {
    $this->site->forceFill(['public_number' => 700451, 'public_slug' => 'fleuve'])->save();
    $item = ($this->rubrique)($this->repere);
    foreach ([route('admin.rubriques.ma-page', $this->site), route('admin.rubriques.site', [$this->site, 'localisation']), route('admin.catalogue.site', $this->site),
        route('admin.catalogue.site', [$this->site, 'demande' => 'rubriques.'.$item->id]), route('admin.catalogue.publier.voir', $this->site)] as $adresse) {
        ($this->ntanova)()->get($adresse)->assertOk()->assertDontSeeText('première publication');
    }
});

test('un double appui ne répond et ne publie qu’une fois', function () {
    $page = ($this->envoyee)();
    $revision = $page->revision;
    foreach ([1, 2] as $_) {
        $this->actingAs($this->directrice)->post(route('ecole.ma-page.proposee.repondre', [$this->mandat, $this->site, $page]), ['geste' => 'confirmer', 'revision' => $revision])->assertSessionHasNoErrors();
    }
    expect($page->refresh()->revision)->toBe($revision + 1);
    foreach ([1, 2] as $_) {
        ($this->ntanova)()->post(route('admin.catalogue.publier.decider', [$this->site, $page]), ['revision' => $revision + 1, 'confirmer' => '1'])->assertSessionHasNoErrors();
    }
    expect($this->site->refresh()->page_version)->toBe(1);
});

test('hors ligne, une rubrique ne dit jamais « Actuellement publié »', function () {
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()->assertDontSeeText('Actuellement publié')->assertSeeText('Dans le brouillon');
    $this->site->forceFill(['public_number' => 700451, 'public_slug' => 'fleuve', 'publication' => Publication::Publiee])->save();
    $this->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()->assertSeeText('Actuellement publié');
});

test('l’école voit les photos de la page à confirmer, et personne d’autre ; un visage caché après l’envoi la fait relire', function () {
    Storage::fake('local');
    config(['espaces.disque' => 'local']);
    ($this->ntanova)()->post(route('admin.rubriques.enregistrer', [$this->site, 'photos']), [
        'kind' => 'cover', 'droit' => 'ecole', 'source' => 'Dossier privé', 'controle_personnes' => '1', 'fichier' => creerImageTest(),
    ])->assertSessionHasNoErrors();
    $photo = CampusSectionProposal::query()->where('section', 'photos')->sole();
    $page = ($this->preparer)();
    expect(array_column($page->seen_sections, 'kept', 'id')[$photo->id] ?? null)->toBeFalse();
    ($this->ntanova)()->post(route('admin.catalogue.publier.preparer', $this->site), [
        'source_origin' => 'relais', 'source_label' => 'Relevé secret REL-1', 'scope_note' => 'Page entière', 'reason' => 'Motif interne', 'propositions' => array_column($page->seen_sections, 'id'),
    ])->assertSessionHasNoErrors();
    $page = CampusPublicationProposal::query()->where('status', 'preparee')->sole();
    $adresse = route('ecole.ma-page.proposee.photo', [$this->mandat, $this->site, $photo]);
    $this->actingAs($this->directrice)->get($adresse)->assertNotFound();
    ($this->envoyer)($page)->assertSessionHasNoErrors();

    $this->actingAs($this->directrice)->get(($this->maPage)())->assertOk()->assertSee($adresse, false)->assertDontSeeText('Dossier privé');
    $this->get($adresse)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'no-store, private');
    $autre = SchoolMembership::factory()->directeurDuSite(Campus::factory()->create())->create();
    $this->actingAs($autre->user)->get(route('ecole.ma-page.proposee.photo', [$autre, $this->site, $photo]))->assertNotFound();
    // Lire la page ne laisse rien derrière : ni photo publiée, ni version nouvelle.
    $this->assertDatabaseCount('campus_media', 0);
    expect($this->site->refresh()->only(['publication', 'page_version', 'landmark']))->toBe(['publication' => Publication::Brouillon, 'page_version' => 0, 'landmark' => null]);

    app(MasquerPhoto::class)->handle($this->fondateur, $this->site->id, $photo->id, $photo->fresh()->revision, '[[0.1,0.1,0.2,0.2]]');
    ($this->repondre)($page)->assertSessionHasErrors('demande');
});
