<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\RetourEnLigne;
use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Admin/demandes.php';

/* Une personne vérifiée demande un retrait : il se fait depuis sa demande. Rien de retiré ne revient par une seule personne. */

const NUMERO_RETIRE = '242060000071';

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_number' => 700650, 'public_slug' => 'flamboyants', 'city' => 'Brazzaville', 'landmark' => 'Portail vert',
        'public_phone' => NUMERO_RETIRE, 'public_phone_agreed_on' => '2026-10-02']);
    $this->site->institution->update(['name' => 'Les Flamboyants']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->fondateur = agentInterne('fondateur');
    $this->admin = agentInterne();
    $this->demande = fn (string $quoi = 'tel'): PublicRequest => PublicRequest::factory()->create(['kind' => 'retrait', 'campus_id' => $this->site->id, 'reply_channel' => 'email', 'reply_state' => 'a_faire',
        'state' => 'ouverte', 'opened_at' => now(), 'versions' => [1 => ['content' => ['origine' => 'fiche', 'aRetirer' => $quoi, 'reponse' => 'email', 'coordonnee' => 'essai@exemple.test'], 'received_at' => now()->toIso8601String(), 'late' => false]]]);
    $this->agir = function (User $agent, PublicRequest $demande, array $champs): TestResponse {
        $this->travel(5)->seconds();
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

        return relireEtConfirmer(route('admin.messages.agir', $demande), $champs + ['version' => $demande->refresh()->row_version]);
    };
    $this->verifiee = function (User $agent, string $quoi = 'tel', string $controle = 'numero'): PublicRequest {
        $demande = ($this->demande)($quoi);
        ($this->agir)($agent, $demande, ['geste' => 'verifier', 'controle' => $controle])->assertSessionHasNoErrors();

        return $demande->refresh();
    };
    $this->page = fn (): TestResponse => $this->get($this->site->adressePublique().'/')->assertOk();
    $this->lire = fn (User $agent, PublicRequest $demande): TestResponse => ouvrirEnInterne($agent, route('admin.messages.detail', $demande))->assertOk();
    $this->file = fn (User $agent): array => array_map(fn ($ligne): string => $ligne->cle, app(DemandesATraiter::class)->lire($agent, $agent->gestesInternes())['lignes']->items());
    $this->photo = fn (): CampusMedia => CampusMedia::factory()->for($this->site)->create(['institution_id' => null, 'kind' => 'cover']);
});

test('le fondateur termine seul un retrait demandé par une personne vérifiée', function () {
    $demande = ($this->verifiee)($this->fondateur);
    ($this->lire)($this->fondateur, $demande)->assertSeeText('Retirer ce numéro')->assertSeeText('+242 06 000 00 71')->assertDontSeeText(['encore à faire dans les fiches', 'en base', 'exécution', 'production']);

    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'C’est retiré : les familles ne voient plus ce numéro. Il reste à répondre à la personne.');

    ($this->page)()->assertDontSee(NUMERO_RETIRE);
    $retrait = CampusSectionProposal::query()->sole();
    expect($retrait)->status->toBe('diffusee')->author_id->toBe($this->fondateur->id)->decided_by->toBe($this->fondateur->id)->published_by->toBe($this->fondateur->id)
        ->and($retrait->public_request_id)->toBe($demande->id)->and($demande->refresh()->decision)->toBe('retiree');
    // Les deux décisions restent lisibles : la demande vérifiée d'abord, le fondateur ensuite.
    $trace = decrypt(DB::table('publication_decisions')->where('action', 'retrait_demande')->sole()->private_snapshot);
    expect($trace)->toMatchArray(['verification' => 'numero', 'section_proposal_id' => $retrait->id, 'verifiee_par' => $this->fondateur->id])->and($trace['verifiee_le'])->not->toBeNull()
        // La trace survit au message effacé : elle ne le cite pas.
        ->and(json_encode($trace))->not->toContain($demande->id)->and($retrait->urgent_reason)->not->toContain($demande->id);

    // Répondre suffit à classer, et rien ne revient dans la liste.
    ($this->agir)($this->fondateur, $demande, ['geste' => 'classer', 'reponse' => 'faite', 'jour' => now('Africa/Brazzaville')->toDateString()])->assertSessionHasNoErrors();
    expect($demande->refresh()->state)->toBe('close')->and(($this->file)($this->fondateur))->toBe([]);
});

test('sans vérification, rien ne se retire depuis la demande', function () {
    $demande = ($this->demande)();
    ($this->lire)($this->fondateur, $demande)->assertDontSeeText('Retirer ce numéro');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasErrors('demande');
    expect(CampusSectionProposal::query()->count())->toBe(0);
    ($this->page)()->assertSee(NUMERO_RETIRE);
});

test('un administrateur masque tout de suite, une autre personne termine, et la demande avance seule', function () {
    $demande = ($this->verifiee)($this->admin);
    ($this->agir)($this->admin, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors();
    ($this->page)()->assertDontSee(NUMERO_RETIRE);
    $retrait = CampusSectionProposal::query()->sole();
    expect($retrait->status)->toBe('envoyee')->and($demande->refresh()->decision)->toBeNull();
    // Une seule ligne attend, pas deux.
    expect(($this->file)($this->fondateur))->toBe(['rubriques.'.$retrait->id]);
    ($this->lire)($this->admin, $demande)->assertSeeText('Une autre personne doit confirmer ce retrait.');

    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $retrait->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $retrait->id, 2);
    expect($demande->refresh()->decision)->toBe('retiree')->and(($this->file)($this->admin))->toBe(['messages.'.$demande->id]);
});

test('un retrait refusé rend la main sur la demande', function () {
    $demande = ($this->verifiee)($this->admin);
    ($this->agir)($this->admin, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE]);
    $retrait = CampusSectionProposal::query()->sole();
    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $retrait->id, null, ['geste' => 'refuser', 'revision' => 1, 'message' => 'Le numéro est juste.']);
    expect(($this->file)($this->admin))->toBe(['messages.'.$demande->id]);
    ($this->lire)($this->admin, $demande)->assertSeeText('Retirer ce numéro');
});

test('un administrateur ne termine jamais seul, même en appelant l’adresse', function () {
    $demande = ($this->verifiee)($this->admin);
    ($this->agir)($this->admin, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE]);
    $retrait = CampusSectionProposal::query()->sole();
    expect(fn () => app(PublierRubrique::class)->clorePourDemande($this->admin, $retrait->id, $demande->refresh()))->toThrow(Exception::class)
        ->and($retrait->refresh()->status)->toBe('envoyee');
});

test('sans demande vérifiée, le retrait du fondateur attend toujours une autre personne', function () {
    $retrait = app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'telephone', NUMERO_RETIRE, 'Raison fictive', null);
    expect(fn () => app(PublierRubrique::class)->clorePourDemande($this->fondateur, $retrait->id, ($this->demande)()))->toThrow(Exception::class)
        ->and($retrait->refresh()->status)->toBe('envoyee');
    // Une demande vérifiée qui parle d'une autre école ne compte pas.
    $ailleurs = ($this->verifiee)($this->fondateur);
    $ailleurs->forceFill(['campus_id' => Campus::factory()->publiee()->enRelecture()->create()->id])->save();
    expect(fn () => app(PublierRubrique::class)->clorePourDemande($this->fondateur, $retrait->id, $ailleurs))->toThrow(Exception::class);
});

test('une photo et une page entière se retirent aussi depuis la demande', function () {
    $photo = ($this->photo)();
    $demande = ($this->verifiee)($this->fondateur, 'photo');
    ($this->lire)($this->fondateur, $demande)->assertSeeText('Retirer cette photo');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'photos', 'cible' => $photo->id])->assertSessionHasNoErrors();
    expect($photo->refresh()->retired_at)->not->toBeNull()->and($demande->refresh()->decision)->toBe('retiree');

    // La page entière demande la direction.
    $numero = ($this->verifiee)($this->fondateur, 'autre');
    ($this->lire)($this->fondateur, $numero)->assertDontSeeText('Retirer toute la page');
    ($this->agir)($this->fondateur, $numero, ['geste' => 'retirer', 'quoi' => 'page'])->assertSessionHasErrors('demande');
    $page = ($this->verifiee)($this->fondateur, 'fiche', 'direction');
    ($this->lire)($this->fondateur, $page)->assertSeeText('Retirer toute la page');
    ($this->agir)($this->fondateur, $page, ['geste' => 'retirer', 'quoi' => 'page'])->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Retiree)->and($page->refresh()->decision)->toBe('retiree');
});

test('un numéro encore écrit dans un texte ne passe pas pour retiré', function () {
    $this->site->forceFill(['landmark' => 'Appeler le 06 000 00 71 devant le portail'])->save();
    $demande = ($this->verifiee)($this->fondateur);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors();
    expect($demande->refresh()->decision)->toBeNull();
    ($this->lire)($this->fondateur, $demande)->assertSeeText('Ce numéro reste écrit dans : le repère.');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'fait'])->assertSessionHasErrors('demande');
    // La case cochée ne suffit pas tant que le numéro se lit encore.
    ($this->agir)($this->fondateur, $demande, ['geste' => 'fait', 'relu' => '1'])->assertSessionHasErrors(['demande' => 'Ce numéro reste écrit dans : le repère. Corrige d’abord ce texte.']);
    $this->site->refresh()->forceFill(['landmark' => 'Portail vert'])->save();
    ($this->agir)($this->fondateur, $demande, ['geste' => 'fait', 'relu' => '1'])->assertSessionHasNoErrors();
    expect($demande->refresh()->decision)->toBe('retiree');
});

test('deux envois du même retrait ne font qu’une demande, quel que soit le motif', function () {
    $adresse = route('admin.rubriques.retrait-urgent', $this->site);
    $champs = ['rubrique' => 'telephone', 'cible' => '06 000 00 71'];
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->post($adresse, $champs + ['motif' => 'Numéro réattribué'])->assertSessionHasNoErrors();
    $this->post($adresse, $champs + ['motif' => 'Numéro réattribué'])->assertSessionHasNoErrors();
    $this->post($adresse, $champs + ['motif' => 'La personne insiste'])->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->count())->toBe(1);

    // Puis la demande arrive et est vérifiée : elle termine le retrait déjà ouvert, sans en créer un autre.
    $demande = ($this->verifiee)($this->fondateur);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->sole()->status)->toBe('diffusee')->and($demande->refresh()->decision)->toBe('retiree');
});

test('NTanova ne remet pas en ligne seule ce qu’elle a retiré en urgence', function () {
    $retrait = app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'telephone', NUMERO_RETIRE, 'Raison fictive', null);
    ouvrirEnInterne($this->fondateur, route('admin.rubriques.index'))->assertOk()->assertSeeText('Une autre personne doit décider.')->assertDontSeeText('Si tu annules');
    $this->post(route('admin.rubriques.agir', [$this->site, $retrait]), ['geste' => 'annuler', 'revision' => 1])->assertSessionHasErrors('demande');
    expect($retrait->refresh()->status)->toBe('envoyee')->and(app(RetourEnLigne::class)->quoi($retrait, $this->site->refresh()))->not->toBeNull();
    ($this->page)()->assertDontSee(NUMERO_RETIRE);
});

test('le numéro retiré ne revient pas par un accord que la même personne note puis publie', function () {
    $demande = ($this->verifiee)($this->fondateur);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE]);
    $noter = function (string $numero): PublicationAgreement {
        $ecran = route('admin.accords.site', [$this->site, 'telephone']);
        $this->travel(1)->minutes();
        $preuve = preuveDAccordSur(ouvrirEnInterne($this->fondateur, $ecran)->assertOk());
        $this->post($ecran, ['accord' => '1', 'accord_le' => now('Africa/Brazzaville')->toDateString(), 'accord_qui' => 'directeur', 'accord_canal' => 'appel', 'numero' => $numero, 'preuve' => $preuve])->assertSessionHasNoErrors();

        return PublicationAgreement::query()->where('section', RubriquePublique::Telephone)->latest('edition')->firstOrFail();
    };
    $publier = fn (User $agent, PublicationAgreement $accord): TestResponse => $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.accords.traiter', $accord), ['geste' => 'publier', 'revision' => $accord->refresh()->revision]);

    $accord = $noter('+242 06 000 00 71');
    $publier($this->fondateur, $accord)->assertSessionHasErrors(['demande' => 'Ce numéro a été retiré de la page. Pour le remettre, il faut une deuxième personne : l’école avec son compte, ou une autre personne qui a le rôle fondateur.']);
    ($this->page)()->assertDontSee(NUMERO_RETIRE);
    ouvrirEnInterne($this->fondateur, route('admin.accords.site', [$this->site, 'telephone']))->assertSeeText('il faut une deuxième personne');

    $publier(agentInterne('fondateur'), $accord)->assertSessionHasNoErrors();
    ($this->page)()->assertSee(NUMERO_RETIRE);
});

test('un autre numéro se publie toujours seul après un retrait', function () {
    $demande = ($this->verifiee)($this->fondateur);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE]);
    $this->travel(1)->minutes();
    $ecran = route('admin.accords.site', [$this->site, 'telephone']);
    $preuve = preuveDAccordSur(ouvrirEnInterne($this->fondateur, $ecran)->assertOk());
    $this->post($ecran, ['accord' => '1', 'accord_le' => now('Africa/Brazzaville')->toDateString(), 'accord_qui' => 'directeur', 'accord_canal' => 'appel', 'numero' => '+242 06 000 00 72', 'preuve' => $preuve])->assertSessionHasNoErrors();
    $accord = PublicationAgreement::query()->sole();
    $this->post(route('admin.accords.traiter', $accord), ['geste' => 'publier', 'revision' => $accord->revision])->assertSessionHasNoErrors();
    ($this->page)()->assertSee('242060000072');
});

test('une page retirée à la demande de sa direction ne revient pas par une seule personne', function () {
    $demande = ($this->verifiee)($this->fondateur, 'fiche', 'direction');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'page'])->assertSessionHasNoErrors();
    $this->travel(5)->seconds();
    $this->post(route('admin.publication.reprendre', $this->site), ['version' => $this->site->refresh()->page_version, 'motif' => 'Reprise'])->assertSessionHasNoErrors();
    $this->site->refresh()->forceFill(['landmark' => 'Portail vert'])->save();
    $this->post(route('admin.catalogue.publier.preparer', $this->site), ['source_origin' => 'fondateur', 'source_label' => 'Visite', 'scope_note' => 'Page du site', 'reason' => 'Retour de la page'])->assertSessionHasNoErrors();
    $page = CampusPublicationProposal::query()->sole();
    $decider = fn (array $champs = []): TestResponse => $this->post(route('admin.catalogue.publier.decider', [$this->site, $page]), $champs + ['revision' => $page->refresh()->revision, 'confirmer' => '1']);
    $this->travel(5)->seconds();
    $decider(['mode_fondateur' => '1'])->assertSessionHasErrors();
    $this->travel(5)->seconds();
    $decider()->assertSessionHasErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);
    $this->get(route('admin.catalogue.publier.voir', $this->site))->assertOk()->assertSeeText('Elle a été retirée à la demande de la direction');

    $this->travel(5)->seconds();
    $this->actingAs($this->admin)->withSession(preuveDeSecondFacteur($this->admin));
    $decider()->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee);
});

/* Le nom d'une personne écrit dans le mot de la direction : il se retire depuis sa demande, comme un numéro ou une photo. */

test('le mot de la direction se retire depuis une demande vérifiée, de toutes les pages de l’école', function () {
    $mot = 'Bienvenue. Demandez Clarisse Exemple à l’accueil.';
    $jour = now('Africa/Brazzaville')->toDateString();
    $voisin = Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['public_number' => 700651, 'public_slug' => 'flamboyants-sud', 'city' => 'Pointe-Noire', 'statement_body' => $mot, 'statement_stated_on' => $jour]);
    $this->site->forceFill(['statement_body' => $mot, 'statement_stated_on' => $jour])->save();
    ($this->page)()->assertSeeText($mot);

    $demande = ($this->verifiee)($this->admin, 'personne');
    ($this->lire)($this->admin, $demande)->assertSeeText('Le mot de la direction')->assertSeeText($mot)->assertSeeText('Retirer ce mot')->assertDontSeeText('La page ne montre plus rien');
    ($this->agir)($this->admin, $demande, ['geste' => 'retirer', 'quoi' => 'mot_direction', 'cible' => 'mot'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'C’est caché : les familles ne voient plus le mot de la direction. Une autre personne doit confirmer ce retrait.');

    // Caché tout de suite, partout, avant la deuxième personne.
    ($this->page)()->assertDontSeeText('Clarisse Exemple');
    $this->get($voisin->adressePublique().'/')->assertOk()->assertDontSeeText('Clarisse Exemple');
    foreach ([$this->site, $voisin] as $lieu) {
        ouvrirEnInterne($this->admin, route('admin.rubriques.ma-page', $lieu))->assertOk()->assertSeeText('Le mot de la direction n’est plus visible depuis');
    }
    $retrait = CampusSectionProposal::query()->sole();
    expect($retrait)->status->toBe('envoyee')->section->toBe('mot_direction')->urgent->toBeTrue()->public_request_id->toBe($demande->id);

    // La personne qui l'a caché ne le remet pas seule en annulant.
    expect(fn () => app(SuivreRubrique::class)->agir($this->admin, $this->site->id, $retrait->id, null, ['geste' => 'annuler', 'revision' => 1]))->toThrow(ValidationException::class);
    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $retrait->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $retrait->id, 2);
    expect($this->site->refresh()->statement_body)->toBeNull()->and($voisin->refresh()->statement_body)->toBeNull()
        // Une information personnelle peut être écrite ailleurs : la demande attend encore une relecture.
        ->and($demande->refresh()->decision)->toBeNull();
});

test('le fondateur retire seul le mot demandé par une personne vérifiée, et personne ne le remet seul', function () {
    $this->site->forceFill(['statement_body' => 'Demandez Clarisse Exemple.', 'statement_stated_on' => now('Africa/Brazzaville')->toDateString()])->save();
    $demande = ($this->verifiee)($this->fondateur, 'personne');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'mot_direction', 'cible' => 'mot'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'C’est retiré : les familles ne voient plus le mot de la direction. Relis la page avant de continuer.');
    expect($this->site->refresh()->statement_body)->toBeNull()->and(CampusSectionProposal::query()->sole())->status->toBe('diffusee')->founder_exception->toBeTrue()
        ->and(decrypt(DB::table('publication_decisions')->where('action', 'retrait_demande')->sole()->private_snapshot)['section'])->toBe('mot_direction');

    // Le remettre : ni en l'écrivant, ni en publiant seul une demande déjà prête.
    $remis = ['statement_body' => 'Demandez Clarisse Exemple.', 'statement_stated_on' => now('Africa/Brazzaville')->toDateString()];
    expect(fn () => app(ProposerRubrique::class)->enregistrer($this->fondateur, $this->site->id, 'mot_direction', null, $remis))->toThrow(ValidationException::class);
    $prete = rubriqueATraiter('envoyee', ['site' => $this->site, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null, 'author_id' => $this->fondateur->id, 'target_key' => 'mot', 'payload' => ['apres' => $remis, 'touche_commun' => true]]);
    expect(fn () => app(PublierRubrique::class)->publierParFondateur($this->fondateur, $this->site->id, $prete->id, 1, 'Remettre le mot'))->toThrow(Exception::class)
        ->and(fn () => app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $prete->id, 1))->toThrow(Exception::class)
        ->and($this->site->refresh()->statement_body)->toBeNull();
});

test('le mot ne se retire en urgence que depuis une demande vérifiée qui parle de cette école', function () {
    $this->site->forceFill(['statement_body' => 'Demandez Clarisse Exemple.', 'statement_stated_on' => now('Africa/Brazzaville')->toDateString()])->save();
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->post(route('admin.rubriques.retrait-urgent', $this->site), ['rubrique' => 'mot_direction', 'cible' => 'mot', 'motif' => 'Raison fictive'])->assertSessionHasErrors('rubrique');
    $retirer = fn (?PublicRequest $demande): CampusSectionProposal => app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'mot_direction', 'mot', 'Raison fictive', null, $demande);
    $ailleurs = ($this->verifiee)($this->fondateur, 'personne');
    $ailleurs->forceFill(['campus_id' => Campus::factory()->publiee()->enRelecture()->create()->id])->save();
    foreach ([null, ($this->demande)('personne'), ($this->verifiee)($this->fondateur, 'photo'), $ailleurs] as $demande) {
        expect(fn () => $retirer($demande))->toThrow(HttpException::class);
    }
    expect(CampusSectionProposal::query()->count())->toBe(0);
});

test('un mot retiré à la demande d’une personne ne revient pas sans que l’école et NTanova le sachent', function (string $texte, string $phrase, bool $parEcole) {
    $jour = now('Africa/Brazzaville')->toDateString();
    $mandat = SchoolMembership::factory()->create(['institution_id' => $this->site->institution_id]);
    $this->site->forceFill(['statement_body' => 'Bienvenue à l’école. Demandez Clarisse Exemple.', 'statement_stated_on' => $jour])->save();
    $rubrique = [$this->site, 'mot_direction'];
    $voir = fn (?User $interne, string $adresse) => ($interne ? ouvrirEnInterne($interne, $adresse) : $this->actingAs($mandat->user)->get($adresse))->assertOk();
    $voir(null, AdressesEcole::rubrique($this->site, 'mot_direction', $mandat))->assertDontSeeText('à la demande d’une personne');
    ($this->agir)($this->fondateur, ($this->verifiee)($this->fondateur, 'personne'), ['geste' => 'retirer', 'quoi' => 'mot_direction', 'cible' => 'mot'])->assertSessionHasNoErrors();
    $this->travel(1)->minutes();

    // Avant d'écrire, chacun le lit ; la raison et le nom restent chez NTanova.
    $voir(null, AdressesEcole::rubrique($this->site, 'mot_direction', $mandat))->assertSeeText('Un mot a été retiré à la demande d’une personne. Relisez que ce texte ne parle plus d’elle.')->assertDontSeeText('Clarisse');
    $voir($this->fondateur, route('admin.rubriques.site', $rubrique))->assertSeeText('Relis que ce texte ne parle plus d’elle.');

    app(ProposerRubrique::class)->enregistrer($parEcole ? $mandat->user : $this->fondateur, $this->site->id, 'mot_direction', $parEcole ? $mandat->id : null,
        ['statement_body' => $texte, 'statement_stated_on' => $jour, 'source_reference' => 'Appel fictif']);
    $item = CampusSectionProposal::query()->where('operation', 'enregistrer')->sole();
    $avertir = function () use ($voir, $phrase, $rubrique, $mandat): void {
        $voir($this->fondateur, route('admin.rubriques.site', $rubrique))->assertSeeText($phrase);
        $voir(null, AdressesEcole::rubrique($this->site, 'mot_direction', $mandat))->assertSeeText($phrase);
    };
    $avertir();
    // Préparé par NTanova : l'école confirme depuis « Ma page », c'est là qu'elle doit le lire.
    if (! $parEcole) {
        $voir(null, AdressesEcole::maPage($this->site, $mandat))->assertSeeText($phrase);
    }
    expect(fn () => app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $item->id, 1))->toThrow(Exception::class);
    app(SuivreRubrique::class)->agir($parEcole ? $this->fondateur : $mandat->user, $this->site->id, $item->id, $parEcole ? null : $mandat->id, ['geste' => $parEcole ? 'approuver' : 'confirmer', 'revision' => 1]);
    $avertir();
    app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $item->id, 2);
    expect($this->site->refresh()->statement_body)->toBe($texte);
    // Un nouveau mot a paru à deux : l'avertissement ne suit pas l'école pour toujours.
    $voir(null, AdressesEcole::rubrique($this->site, 'mot_direction', $mandat))->assertDontSeeText('Un mot a été retiré à la demande d’une personne.');
})->with([
    'le même, écrit autrement' => ['BIENVENUE a l’ecole.   Demandez Clarisse Exemple', 'Ce mot a été retiré à la demande d’une personne.'],
    'un autre' => ['Bienvenue à tous.', 'Un mot a été retiré à la demande d’une personne.'],
])->with(['préparé par NTanova' => false, 'envoyé par l’école' => true]);

test('l’écran montre les autres textes et n’affirme jamais qu’une personne n’y est plus', function () {
    $this->site->forceFill(['landmark' => 'Derrière la maison de Clarisse Exemple', 'curriculum_note' => 'Cours du soir avec Clarisse Exemple'])->save();
    $demande = ($this->verifiee)($this->fondateur, 'personne');
    ($this->lire)($this->fondateur, $demande)->assertDontSeeText('La page ne montre plus rien')->assertSeeText('NTanova ne peut pas savoir')
        ->assertSeeText('Derrière la maison de Clarisse Exemple')->assertSee(route('admin.rubriques.site', [$this->site, 'localisation']), false)
        ->assertSeeText('Cours du soir avec Clarisse Exemple')->assertSee(route('admin.rubriques.site', [$this->site, 'enseignement']), false);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'fait', 'relu' => '1'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'C’est noté : tu as relu la page, et l’information n’y est plus. Il reste à répondre à la personne.');
});

test('chaque photo se retire avec son nom, se voit à la relecture, et une deuxième se retire sans vérifier de nouveau', function () {
    $photos = CampusMedia::factory()->for($this->site)->count(2)->create(['institution_id' => null, 'kind' => 'gallery']);
    $demande = ($this->verifiee)($this->fondateur, 'photo');
    ($this->lire)($this->fondateur, $demande)->assertSee('aria-label="Retirer cette photo : Photo de galerie'."\u{A0}".'1"', false)->assertSee('aria-label="Retirer cette photo : Photo de galerie'."\u{A0}".'2"', false);

    $this->travel(5)->seconds();
    $relue = $this->followingRedirects()->from(route('admin.messages.detail', $demande))
        ->post(route('admin.messages.agir', $demande), ['version' => $demande->row_version, 'geste' => 'retirer', 'quoi' => 'photos', 'cible' => $photos[1]->id])->assertOk()
        ->assertSee(route('annuaire.media', [$this->site->public_number, $photos[1]->public_code, 'apercu']), false)->assertSeeText('Photo de galerie'."\u{A0}".'2');
    // La relecture d'un message reste dans « Messages ».
    expect(HTMLDocument::createFromString($relue->getContent(), LIBXML_NOERROR)->querySelector('a[href="'.route('admin.messages.index').'"][aria-current]'))->not->toBeNull();

    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'photos', 'cible' => $photos[1]->id])->assertSessionHasNoErrors();
    ($this->lire)($this->fondateur, $demande)->assertDontSeeText('Retirer cette photo')->assertSeeText('Retirer autre chose');
    $verification = $demande->refresh()->handling['removal'];
    ($this->agir)($this->fondateur, $demande, ['geste' => 'autre_chose'])->assertSessionHasNoErrors();
    expect($demande->refresh())->decision->toBeNull()->and($demande->handling['removal']['checked_at'])->toBe($verification['checked_at']);
    ($this->lire)($this->fondateur, $demande)->assertSeeText('Une photo est déjà retirée.')->assertSeeText('Retirer cette photo')->assertDontSeeText('Vérifier la personne');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'photos', 'cible' => $photos[0]->id])->assertSessionHasNoErrors();
    expect(CampusMedia::query()->actifs()->count())->toBe(0)->and($demande->refresh()->decision)->toBe('retiree');
    // Plus rien à retirer : la réponse seule.
    ($this->lire)($this->fondateur, $demande)->assertDontSeeText('Retirer autre chose');
});

test('revenir sur une relecture déjà servie nomme le message et y ramène', function () {
    $demande = ($this->verifiee)($this->fondateur);
    $this->travel(5)->seconds();
    $adresse = route('admin.messages.detail', $demande);
    $relire = $this->from($adresse)->post(route('admin.messages.agir', $demande), ['version' => $demande->row_version, 'geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->headers->get('Location');
    $cle = basename($relire);
    $this->post(route('admin.messages.agir', $demande), ['relecture' => $cle])->assertSessionHasNoErrors();
    $attendu = '« Retirer ce numéro » : cette page de confirmation a déjà servi, ou a expiré. Regarde où en est ce message avant de recommencer.';
    $this->get($relire)->assertRedirect($adresse)->assertSessionHasErrors(['relecture' => $attendu]);
    $this->post(route('admin.messages.agir', $demande), ['relecture' => $cle])->assertRedirect($adresse)->assertSessionHasErrors(['relecture' => $attendu]);
    // La session n'a plus rien : l'adresse suffit pour revenir au message, et une relecture inconnue ne parle pas d'accès.
    $this->post(route('admin.messages.agir', $demande), ['relecture' => 'A'.substr($cle, 1).'x'])->assertRedirect($adresse)
        ->assertSessionHasErrors(['relecture' => 'Cette page de confirmation a déjà servi, ou a expiré. Regarde où en est ce message avant de recommencer.']);
    $this->get(route('admin.relire', str_repeat('A', 24)))->assertRedirect(route('admin'))
        ->assertSessionHasErrors(['relecture' => 'Cette page de confirmation a déjà servi, ou a expiré. Regarde ce qui a changé avant de recommencer.']);
});

test('une fois le retrait fait, la liste, « À traiter » et le dossier disent qu’il reste à répondre', function () {
    $demande = ($this->verifiee)($this->fondateur);
    ouvrirEnInterne($this->fondateur, route('admin.messages.index'))->assertSeeText('Urgent');
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors();

    ouvrirEnInterne($this->fondateur, route('admin.messages.index'))->assertDontSeeText('Urgent')->assertSeeText('À répondre')->assertSeeText('Une information retirée de la page');
    ($this->lire)($this->fondateur, $demande)->assertSeeText('Une information retirée de la page')->assertDontSeeText('Une information à retirer');
    $file = app(DemandesATraiter::class)->lire($this->fondateur, $this->fondateur->gestesInternes());
    expect($file['nombres'])->toMatchArray(['verifier' => 0, 'messages' => 1])->and($file['premierRetrait'])->toBeNull()
        ->and($file['lignes']->items()[0])->etat->toBe('À répondre')->retrait->toBeFalse()->changement->toBe('Retrait fait. Il reste à répondre à la personne.');
    foreach ([route('admin'), route('admin.catalogue.site', $this->site)] as $ecran) {
        ouvrirEnInterne($this->fondateur, $ecran)->assertOk()->assertSeeText('Réponds à la personne, puis classe le message.')->assertDontSeeText(['Retrait demandé', 'À retirer de la page']);
    }
});

test('un accord noté pour un numéro retiré attend une deuxième personne, hors de « À publier »', function () {
    $demande = ($this->verifiee)($this->fondateur);
    ($this->agir)($this->fondateur, $demande, ['geste' => 'retirer', 'quoi' => 'telephone', 'cible' => NUMERO_RETIRE])->assertSessionHasNoErrors();
    $this->travel(1)->minutes();
    $noter = route('admin.accords.noter', [$this->site, RubriquePublique::Telephone]);
    $this->post($noter, ['preuve' => preuveDAccordSur(ouvrirEnInterne($this->fondateur, route('admin.accords.site', [$this->site, RubriquePublique::Telephone]))), 'numero' => NUMERO_RETIRE, 'accord_le' => now('Africa/Brazzaville')->toDateString(), 'accord_qui' => 'directeur', 'accord_canal' => 'appel', 'accord' => '1'])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Accord noté. Il attend une deuxième personne avant de paraître.');
    $accord = PublicationAgreement::query()->sole();
    $nombres = fn (User $qui): array => app(DemandesATraiter::class)->lire($qui, $qui->gestesInternes())['nombres'];

    expect($nombres($this->fondateur)['publier'])->toBe(0);
    foreach ([route('admin'), route('admin.catalogue.site', $this->site), route('admin.accords')] as $ecran) {
        ouvrirEnInterne($this->fondateur, $ecran)->assertOk()->assertSeeText('En attente')->assertSeeText('Pour le remettre, il faut une deuxième personne')->assertSee(route('admin.accords.site', [$this->site, RubriquePublique::Telephone]), false);
    }
    // Une autre personne au rôle fondateur peut, elle, le publier.
    $second = agentInterne('fondateur');
    expect($nombres($second)['publier'])->toBe(1);
    ouvrirEnInterne($second, route('admin'))->assertOk()->assertDontSeeText('Pour le remettre, il faut une deuxième personne');
    app(AccordDePublication::class)->traiter($second, $accord->id, 'publier', $accord->revision);
    expect($accord->refresh()->status)->toBe('diffuse');
});

function preuveDAccordSur(TestResponse $page): string
{
    preg_match('/name="preuve" value="([0-9a-f]{64})"/', $page->getContent(), $lu);

    return $lu[1] ?? '';
}
