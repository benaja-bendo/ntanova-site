<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\PresenterSite;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\Enseignement;

/* Après un retrait urgent, le numéro de l'enseigne ne prend pas la place : l'école ne l'a jamais relu. */

const RETIRE = '242060000011';
const ENSEIGNE = '242060000022';

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700620, 'public_slug' => 'acacias', 'city' => 'Brazzaville', 'landmark' => 'Portail vert', 'signboard_phone' => ENSEIGNE]);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->autreContact = 'Poser une question';
    $this->decideur = agentInterne('decideur');
    $this->publieur = agentInterne('publication');
    $this->page = fn () => $this->get($this->site->adressePublique().'/')->assertOk();
    $this->ancien = fn () => $this->site->forceFill(['public_phone' => RETIRE, 'public_phone_agreed_on' => '2026-12-01'])->save();
    // Un numéro donné par l'école, déjà en ligne.
    $this->accord = fn (string $numero, int $edition = 1): PublicationAgreement => PublicationAgreement::factory()->for($this->site)->create([
        'membership_id' => $this->direction->id, 'author_id' => $this->direction->user_id, 'section' => RubriquePublique::Telephone, 'edition' => $edition, 'status' => 'constate',
        'verified_by' => $this->decideur->id, 'verified_at' => now(), 'published_by' => $this->publieur->id, 'published_at' => now(), 'observed_at' => now(), 'payload' => ['numero' => $numero],
    ]);
    $this->urgence = function (bool $compte, string $numero = RETIRE): CampusSectionProposal {
        $this->travel(1)->minutes();
        $item = app(ProposerRubrique::class)->retirerEnUrgence($compte ? $this->direction->user : agentInterne('fondateur'), $this->site->id, 'telephone', $numero, 'Numéro fictif réattribué', $compte ? $this->direction->id : null);
        $this->travel(1)->minutes();

        return $item;
    };
    $this->decider = fn (CampusSectionProposal $item, string $geste) => app(SuivreRubrique::class)->agir($this->decideur, $this->site->id, $item->id, null,
        ['geste' => $geste, 'revision' => $item->refresh()->revision, 'message' => 'Raison fictive']);
    $this->aucunNumero = function (): void {
        ($this->page)()->assertDontSee(['tel:', 'wa.me', '"telephone"', RETIRE, ENSEIGNE], false)
            ->assertDontSeeText(['06 000 00 11', '06 000 00 22', 'l’enseigne'])->assertSeeText($this->autreContact);
    };
});

test('aucun numéro d’enseigne ne prend la place, ni avant ni après la décision de NTanova', function (bool $compte) {
    if (! $compte) {
        // Personne pour répondre : la page dit qu'elle n'a pas de numéro, et comment prévenir.
        $this->direction->delete();
        $this->autreContact = PresenterSite::SANS_CONTACT;
    }
    ($this->ancien)();
    ($this->page)()->assertSee('tel:+'.RETIRE, false);

    $item = ($this->urgence)($compte);
    ($this->aucunNumero)();

    ($this->decider)($item, 'approuver');
    app(PublierRubrique::class)->handle($this->publieur, $this->site->id, $item->id, $item->refresh()->revision);
    ($this->aucunNumero)();
    // Il reste en base : il aide à reconnaître une école, et son dossier dit pourquoi il n'est pas public.
    expect($this->site->refresh()->signboard_phone)->toBe(ENSEIGNE);
    ouvrirEnInterne(agentInterne('fondateur'), route('admin.catalogue.site', $this->site))->assertOk()
        ->assertSeeText('06 000 00 22')->assertSeeText('Caché depuis le retrait urgent du '.Enseignement::date($item->created_at));
})->with(['école avec un compte' => true, 'école sans compte' => false]);

test('le même numéro sur l’enseigne ne revient pas non plus', function () {
    ($this->ancien)();
    $this->site->forceFill(['signboard_phone' => RETIRE])->save();

    ($this->urgence)(true);

    ($this->aucunNumero)();
});

test('un retrait refusé rend la page d’avant, avec le numéro d’origine', function () {
    ($this->ancien)();
    $item = ($this->urgence)(true);

    ($this->decider)($item, 'refuser');

    ($this->page)()->assertSee('tel:+'.RETIRE, false)->assertDontSee(ENSEIGNE);
});

test('le numéro que l’école redonne paraît, et sa fin ordinaire rend l’enseigne', function () {
    ($this->accord)(RETIRE);
    $item = ($this->urgence)(true);
    ($this->decider)($item, 'approuver');
    app(PublierRubrique::class)->handle($this->publieur, $this->site->id, $item->id, $item->refresh()->revision);
    ($this->aucunNumero)();

    $nouveau = ($this->accord)('242060000033', 2);
    ($this->page)()->assertSee('tel:+242060000033', false)->assertDontSee(ENSEIGNE);

    app(AccordDePublication::class)->retirer($this->direction->user, $this->direction->id, $this->site->id, RubriquePublique::Telephone, $nouveau->id, $nouveau->revision);
    ($this->page)()->assertSee('tel:+'.ENSEIGNE, false)->assertSeeText('l’enseigne');
});

test('aucun écran de l’école n’annonce l’enseigne, et l’accueil propose de donner un numéro', function () {
    ($this->accord)(RETIRE);
    $ecrans = ['accords' => route('ecole.page.accords.index', [700620, 'telephone']), 'page' => route('ecole.page.hub', 700620)];
    $this->actingAs($this->direction->user)->get($ecrans['accords'])->assertOk()->assertSeeText('L’enseigne porte un autre numéro, +242 06 000 00 22');

    ($this->urgence)(true);

    $this->get($ecrans['accords'])->assertOk()->assertDontSeeText('enseigne');
    // L'enseigne n'est plus proposée à un second retrait : personne ne la voit.
    $this->get($ecrans['page'])->assertOk()->assertDontSeeText(['06 000 00 22', 'Enseigne relevée', 'Un autre numéro reste affiché']);
    $this->get(route('ecole.page.espace', 700620))->assertOk()->assertSeeText('Ajouter un numéro');
});
