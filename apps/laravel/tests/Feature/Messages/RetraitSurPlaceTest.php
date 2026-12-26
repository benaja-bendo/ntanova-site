<?php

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
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Une personne vérifiée demande un retrait : il se fait depuis sa demande. Rien de retiré ne revient par une seule personne. */

const NUMERO_RETIRE = '242060000071';

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700650, 'public_slug' => 'flamboyants', 'city' => 'Brazzaville', 'landmark' => 'Portail vert',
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
    $ailleurs->forceFill(['campus_id' => Campus::factory()->publiee()->create()->id])->save();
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

function preuveDAccordSur(TestResponse $page): string
{
    preg_match('/name="preuve" value="([0-9a-f]{64})"/', $page->getContent(), $lu);

    return $lu[1] ?? '';
}
