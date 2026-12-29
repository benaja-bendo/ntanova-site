<?php

use App\Actions\Mandats\RetirerMandat;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Place;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

/*
 * Un prix ou un numéro repris de l'ancien site paraît sans accord enregistré ici. Une école sans compte demande de l'ôter :
 * il quitte la page partout, sans faux accord, et la décision garde qui, quand et pourquoi.
 */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 23)->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'traversee', 'public_number' => 700503, 'city' => 'Ouesso', 'landmark' => 'Face au marché fictif',
        'public_phone' => '242060000031', 'public_phone_agreed_on' => '2026-10-02']);
    $this->site->institution->update(['name' => 'La Traversée fictive']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->prix = CampusFee::factory()->for($this->site)->create(['cycle' => 'primaire', 'level_label' => 'CM2', 'minimum' => 15000, 'maximum' => 15000, 'confirmed_on' => '2026-10-03']);
    $this->page = $this->site->adressePublique().'/';
    $this->fondateur = agentInterne('fondateur');
    $this->ecran = fn (string $rubrique): string => route('admin.accords.site', [$this->site, $rubrique]);
    $this->ouvrir = fn (string $rubrique, ?User $agent = null): TestResponse => $this->actingAs($agent ?? $this->fondateur)->withSession(preuveDeSecondFacteur($agent ?? $this->fondateur))->get(($this->ecran)($rubrique))->assertOk();
    $this->preuve = fn (string $rubrique, ?User $agent = null): string => HTMLDocument::createFromString(($this->ouvrir)($rubrique, $agent)->getContent(), LIBXML_NOERROR)
        ->querySelector('input[name="ancienne"]')?->getAttribute('value') ?? str_repeat('0', 64);
    $this->envoyer = fn (string $rubrique, string $preuve, string $motif = 'La directrice a appelé.'): TestResponse => $this->from(($this->ecran)($rubrique))
        ->post(route('admin.accords.retirer-ancienne', [$this->site, $rubrique]), ['ancienne' => $preuve, 'motif' => $motif]);
    $this->retirer = fn (string $rubrique, string $motif = 'La directrice a appelé.'): TestResponse => ($this->envoyer)($rubrique, ($this->preuve)($rubrique), $motif);
    $this->noter = function (string $rubrique, array $contenu): PublicationAgreement {
        $preuve = HTMLDocument::createFromString(($this->ouvrir)($rubrique)->getContent(), LIBXML_NOERROR)->querySelector('input[name="preuve"]')->getAttribute('value');
        $this->post(($this->ecran)($rubrique), $contenu + ['preuve' => $preuve, 'accord' => '1', 'accord_le' => '2026-12-22', 'accord_qui' => 'directeur', 'accord_canal' => 'appel'])->assertSessionHasNoErrors();
        $item = PublicationAgreement::query()->where('section', $rubrique)->latest('edition')->firstOrFail();
        $this->post(route('admin.accords.traiter', $item), ['geste' => 'publier', 'revision' => $item->revision])->assertSessionHasNoErrors();

        return $item->refresh();
    };
});

test('un ancien prix se montre avec sa date, puis quitte la page, la recherche et les filtres sans toucher au reste', function () {
    $filtre = '/ecoles/?'.http_build_query(['frais' => '15000-30000']);
    $this->get($this->page)->assertOk()->assertSeeText(fcfa('15 000 FCFA'));
    $this->get($filtre)->assertOk()->assertSeeText('La Traversée fictive');
    ($this->ouvrir)('frais')->assertSeeTextInOrder(['Aujourd’hui en ligne', fcfa('15 000 FCFA'), 'Publication autorisée le 3 octobre 2026', 'Retirer ce prix', 'La page, elle, reste en ligne', 'Noter l’accord de l’école']);

    ($this->retirer)('frais', ' ')->assertSessionHasErrors('motif');
    expect($this->prix->refresh()->retired_at)->toBeNull();
    ($this->retirer)('frais')->assertRedirect(($this->ecran)('frais'))->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Retiré. Ce prix n’est plus sur la page. La page, elle, reste en ligne.');
    ($this->ouvrir)('frais')->assertDontSeeText('Aujourd’hui en ligne')->assertDontSeeText(fcfa('15 000'));

    $this->get($this->page)->assertOk()->assertDontSeeText('FCFA')->assertSee('tel:+242060000031')->assertSeeText('Face au marché fictif')->assertDontSeeText('La directrice a appelé');
    $this->get($filtre)->assertOk()->assertDontSeeText('La Traversée fictive');
    expect($this->prix->refresh()->retired_at)->not->toBeNull()->and(PublicationAgreement::query()->count())->toBe(0)
        ->and($this->site->refresh()->publication)->toBe(Publication::Publiee);
});

test('un ancien prix qui ne paraît pas aujourd’hui ne revient pas plus tard', function () {
    $cycle = CampusCycle::factory()->for($this->site)->create(['cycle' => 'college', 'retired_at' => now()]);
    $endormi = CampusFee::factory()->for($this->site)->create(['cycle' => 'college', 'minimum' => 27000, 'maximum' => 27000]);
    ($this->retirer)('frais')->assertSessionHasNoErrors();
    $cycle->forceFill(['retired_at' => null])->save();
    expect($endormi->refresh()->retired_at)->not->toBeNull();
    $this->get($this->page)->assertOk()->assertDontSeeText(fcfa('27 000'));
});

test('un ancien numéro quitte la page et ne revient pas par l’enseigne quand c’est le même', function () {
    $this->site->forceFill(['signboard_phone' => '242060000031', 'surveyed_at' => now()])->save();
    ($this->ouvrir)('telephone')->assertSeeTextInOrder(['Aujourd’hui en ligne', '+242 06 000 00 31', 'Publication autorisée le 2 octobre 2026', 'Retirer ce numéro'])->assertDontSeeText('L’enseigne porte un autre numéro');
    ($this->retirer)('telephone')->assertSessionHas('status', 'Retiré. Ce numéro n’est plus sur la page. La page, elle, reste en ligne.');
    $this->get($this->page)->assertOk()->assertDontSee('242060000031')->assertDontSee('tel:+242')->assertDontSee('"telephone"', false)->assertSeeText(fcfa('15 000 FCFA'));
    expect($this->site->refresh()->only(['public_phone', 'public_phone_agreed_on', 'signboard_phone']))->toBe(['public_phone' => null, 'public_phone_agreed_on' => null, 'signboard_phone' => null]);
});

test('le bouton final dit ce qu’il retire', function () {
    $bouton = fn (string $rubrique): string => trim(HTMLDocument::createFromString(($this->ouvrir)($rubrique)->getContent(), LIBXML_NOERROR)->querySelector('form:has([name=ancienne]) button')->textContent);
    expect($bouton('frais'))->toBe('Retirer ce prix')->and($bouton('telephone'))->toBe('Retirer ce numéro');
    CampusFee::factory()->for($this->site)->create(['cycle' => 'primaire', 'level_label' => 'CE1']);
    expect($bouton('frais'))->toBe('Retirer ces prix');
});

test('un autre numéro sur l’enseigne garde la règle d’un accord retiré, et l’écran le dit avant et après', function () {
    $this->site->forceFill(['signboard_phone' => '242060000032', 'surveyed_at' => now()])->save();
    ($this->ouvrir)('telephone')->assertSeeText('L’enseigne porte un autre numéro, +242 06 000 00 32');
    ($this->retirer)('telephone')->assertSessionHas('status', 'Retiré. Ce numéro n’est plus sur la page, qui reste en ligne. Elle montre maintenant le numéro de l’enseigne : +242 06 000 00 32.');
    $this->get($this->page)->assertOk()->assertDontSee('242060000031')->assertSee('tel:+242060000032')->assertSeeText('Numéro relevé sur l’enseigne');
});

test('une école qui a un compte décide elle-même : aucun bouton, et l’adresse refuse', function (string $rubrique) {
    $preuve = ($this->preuve)($rubrique);
    SchoolMembership::factory()->directeurDuSite($this->site)->create();
    ($this->ouvrir)($rubrique)->assertSeeText('Aujourd’hui en ligne')->assertSeeText('Cette école a un compte')->assertSeeText('C’est à l’école de décider pour')->assertDontSee('name="ancienne"', false);
    ($this->envoyer)($rubrique, $preuve)->assertSessionHasErrors('representation');
    expect($this->prix->refresh()->retired_at)->toBeNull()->and($this->site->refresh()->public_phone)->toBe('242060000031')
        ->and(DB::table('publication_decisions')->count())->toBe(0);
})->with(['frais', 'telephone']);

test('l’école qui a un compte peut demander le retrait urgent de son ancien numéro', function () {
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->actingAs($mandat->user)->get(route('ecole.page.hub', $this->site->public_number))->assertOk()
        ->assertSeeText('Retirer le numéro en urgence')->assertSee('name="cible" value="242060000031"', false);
});

test('l’écran du téléphone montre à l’école son ancien numéro en ligne et mène au retrait urgent, seul geste pour l’ôter', function () {
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $ecran = fn (): HTMLDocument => HTMLDocument::createFromString($this->actingAs($mandat->user)->get(route('ecole.page.accords.index', [$this->site->public_number, 'telephone']))->assertOk()->getContent(), LIBXML_NOERROR);
    $bloc = $ecran()->querySelector('[aria-labelledby=titre-en-ligne]');
    expect($bloc?->textContent)->toContain('+242 06 000 00 31')->toContain('Repris de l’ancien site NTanova · Publication autorisée le 2 octobre 2026.')
        ->and($bloc->querySelector('form'))->toBeNull()
        ->and($bloc->querySelector('a')->getAttribute('href'))->toEndWith('/'.$this->site->public_number.'/page-publique?retrait=telephone#titre-retrait-urgent')
        ->and($ecran()->querySelector('main')->textContent)->toContain('Aucun accord donné dans cet espace.')->not->toContain('Aucun accord enregistré');

    // Demandé, le retrait masque aussitôt : l'écran ne dit plus que le numéro est en ligne.
    $this->post(route('ecole.page.retrait-urgent', $this->site->public_number), ['rubrique' => 'telephone', 'cible' => '242060000031', 'motif' => 'Numéro réattribué.'])->assertSessionHasNoErrors();
    expect($ecran()->querySelector('[aria-labelledby=titre-en-ligne]'))->toBeNull();
    $this->get($this->page)->assertOk()->assertDontSee('242060000031');
    // NTanova lit la même chose, sans une consigne déjà suivie.
    ouvrirEnInterne(agentInterne('fondateur'), route('admin.accords.site', [$this->site, 'telephone']))->assertOk()
        ->assertSeeText('Ce numéro n’est plus sur la page')->assertDontSeeText(['Aujourd’hui en ligne', 'lui permet d’en demander le retrait']);
});

test('la décision garde qui, quand et pourquoi, chiffrée, et se lit dans l’historique de l’école', function () {
    ($this->retirer)('frais', 'Appel de la directrice')->assertSessionHasNoErrors();
    ($this->retirer)('telephone', 'Numéro d’un ancien gardien')->assertSessionHasNoErrors();
    $decisions = DB::table('publication_decisions')->where('campus_id', $this->site->id)->orderBy('id')->get();
    expect($decisions->pluck('action')->all())->toBe(['retirer_ancien_prix', 'retirer_ancien_numero'])
        ->and($decisions->pluck('actor_id')->unique()->all())->toBe([$this->fondateur->id])
        ->and(decrypt($decisions[0]->reason))->toBe('Appel de la directrice')
        ->and($decisions->toJson().Activity::query()->get()->toJson())->not->toContain('directrice')->not->toContain('gardien')->not->toContain('242060000031')->not->toContain('FCFA');

    foreach ([['site' => $this->site->id], ['circuit' => 'accords', 'origine' => 'ntanova'], ['statut' => 'ancienne_retiree']] as $filtres) {
        $this->get(route('admin.historique', $filtres))->assertOk()->assertSeeText('2 changements')->assertSeeText('Frais de scolarité, repris de l’ancien site')
            ->assertSeeText('Pourquoi : Appel de la directrice')->assertSeeText('Pourquoi : Numéro d’un ancien gardien')->assertSeeText($this->fondateur->name.' (NTanova) l’a retiré de la page.')->assertSeeText('Le 23 décembre 2026 à 10 h 00');
    }
    $this->get(route('admin.historique', ['circuit' => 'accords', 'origine' => 'ecole']))->assertOk()->assertSeeText('Aucun changement');
    $this->get(route('admin.catalogue.site', $this->site))->assertOk()->assertSeeText('Téléphone public, repris de l’ancien site · Retiré de la page');
    // Relire sans publier ne donne pas la raison.
    $relecteur = agentInterne('relecteur');
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))->get(route('admin.historique', ['site' => $this->site->id]))->assertOk()
        ->assertSeeText('repris de l’ancien site')->assertDontSeeText('Appel de la directrice');
});

test('un deuxième appui ne refait rien, et un écran resté ouvert ne touche pas à l’accord noté depuis', function () {
    $preuve = ($this->preuve)('telephone');
    ($this->envoyer)('telephone', $preuve)->assertSessionHasNoErrors();
    ($this->envoyer)('telephone', $preuve)->assertSessionHasNoErrors()->assertSessionHas('status', 'C’est déjà retiré. Ce numéro n’est plus sur la page.');
    expect(DB::table('publication_decisions')->count())->toBe(1)->and($this->site->refresh()->page_version)->toBe(1);

    $accord = ($this->noter)('telephone', ['numero' => '06 000 00 33']);
    ($this->envoyer)('telephone', $preuve)->assertSessionHasErrors(['ancienne' => 'Cet ancien numéro n’est déjà plus sur la page. Rien d’autre n’a changé.']);
    expect($accord->refresh()->status)->toBe('diffuse');
    $this->get($this->page)->assertOk()->assertSee('tel:+242060000033')->assertDontSee('242060000031');

    // L'accord est retiré à son tour : rien d'ancien ne revient.
    $this->post(route('admin.accords.traiter', $accord), ['geste' => 'retirer', 'revision' => $accord->revision, 'motif' => 'Encore un appel'])->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertDontSee('tel:+242');
});

test('un accord noté qui remplaçait l’ancienne valeur ne la fait pas revenir en partant', function (string $rubrique, array $contenu, string $ancien) {
    $accord = ($this->noter)($rubrique, $contenu);
    ($this->ouvrir)($rubrique)->assertDontSeeText('repris de l’ancien site');
    $this->post(route('admin.accords.traiter', $accord), ['geste' => 'retirer', 'revision' => $accord->revision, 'motif' => 'La directrice a appelé.'])->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertDontSeeText($ancien);
    ($this->ouvrir)($rubrique)->assertDontSeeText('Aujourd’hui en ligne');
})->with([
    'un prix' => ['frais', ['tarifs' => [['cycle' => 'primaire', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '18000', 'periode' => 'mois']]], fcfa('15 000 FCFA')],
    'un numéro' => ['telephone', ['numero' => '06 000 00 33'], '+242 06 000 00 31'],
]);

test('un prix changé depuis l’ouverture de l’écran ne part pas sans relecture', function () {
    $preuve = ($this->preuve)('frais');
    CampusFee::factory()->for($this->site)->create(['cycle' => 'primaire', 'level_label' => 'CE1', 'minimum' => 12000, 'maximum' => 12000]);
    ($this->envoyer)('frais', $preuve)->assertSessionHasErrors('ancienne');
    expect($this->prix->refresh()->retired_at)->toBeNull();
    ($this->ouvrir)('frais')->assertSeeText('Retirer ces prix')->assertSeeText('Seuls ces prix quittent la page.');
});

test('le niveau de la page reste celui que l’école a mérité', function () {
    ($this->ouvrir)('frais');
    $dossier = route('admin.catalogue.site', $this->site);
    $preuve = HTMLDocument::createFromString($this->get($dossier)->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('input[name="preuve"]')->getAttribute('value');
    $this->from($dossier)->post(route('admin.catalogue.oui.noter', $this->site), ['oui_le' => '2026-12-22', 'oui_qui' => 'directeur', 'oui_canal' => 'appel', 'relue' => '1', 'preuve' => $preuve])->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertSeeText('Vérifiée avec l’école');
    ($this->retirer)('frais')->assertSessionHasNoErrors();
    ($this->retirer)('telephone')->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertSeeText('Vérifiée avec l’école')->assertDontSeeText('FCFA')->assertDontSee('tel:+242');
});

test('seul qui publie retire, une page hors ligne ne propose rien, et la place dans le dossier est gardée', function () {
    $preuve = ($this->preuve)('frais');
    $relecteur = agentInterne('relecteur');
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur));
    ($this->envoyer)('frais', $preuve)->assertForbidden();

    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $place = new Place(dossier: $this->site->id);
    $retour = $this->post($place->sur(route('admin.accords.retirer-ancienne', [$this->site, 'frais'])), ['ancienne' => $preuve, 'motif' => 'Appel'])->assertSessionHasNoErrors();
    expect($retour->headers->get('Location'))->toContain('dossier')->toContain('/frais');

    $this->site->forceFill(['publication' => Publication::Brouillon])->save();
    ($this->ouvrir)('telephone')->assertDontSeeText('Aujourd’hui en ligne')->assertDontSee('name="ancienne"', false);
});

describe('l’école qui a un compte retire elle-même son ancien prix', function () {
    beforeEach(function () {
        $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
        $this->prixEcole = route('ecole.page.accords.index', [$this->site->public_number, 'frais']);
        $this->retraitEcole = route('ecole.page.accords.retirer-ancien-prix', $this->site->public_number);
        $this->lireEcole = fn (): TestResponse => $this->actingAs($this->direction->user)->get($this->prixEcole)->assertOk();
        $this->preuveEcole = fn (): ?string => HTMLDocument::createFromString(($this->lireEcole)()->getContent(), LIBXML_NOERROR)->querySelector('input[name="ancienne"]')?->getAttribute('value');
        $this->retirerEcole = fn (string $preuve, array $champs = ['retrait' => 'on']): TestResponse => $this->from($this->prixEcole)->post($this->retraitEcole, ['ancienne' => $preuve] + $champs);
    });

    test('elle lit le prix et sa date, le retire sans raison à donner, et sa page reste en ligne', function () {
        $this->actingAs($this->direction->user)->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->assertSee('href="'.$this->prixEcole.'"', false);
        ($this->lireEcole)()->assertSeeTextInOrder(['Aujourd’hui en ligne', fcfa('15 000 FCFA'), 'Publication autorisée le 3 octobre 2026', 'Ma page, elle, reste en ligne', 'Retirer ce prix'])->assertDontSee('name="motif"', false);
        $preuve = ($this->preuveEcole)();
        ($this->retirerEcole)($preuve, [])->assertSessionHasErrors('retrait');
        expect($this->prix->refresh()->retired_at)->toBeNull();
        ($this->retirerEcole)($preuve)->assertRedirect($this->prixEcole)->assertSessionHas('status', 'Retiré. Ce prix n’est plus sur votre page. La page, elle, reste en ligne.');
        ($this->retirerEcole)($preuve)->assertRedirect($this->prixEcole)->assertSessionHas('status', 'C’est déjà retiré. Ce prix n’est plus sur la page.');
        ($this->lireEcole)()->assertDontSeeText(fcfa('15 000'));
        $this->get($this->page)->assertOk()->assertDontSeeText('FCFA')->assertSee('tel:+242060000031')->assertSeeText('Face au marché fictif');
        expect(DB::table('publication_decisions')->sole())->action->toBe('retirer_ancien_prix_ecole')->actor_id->toBe($this->direction->user_id)
            ->and($this->site->refresh()->only(['page_version', 'publication']))->toBe(['page_version' => 1, 'publication' => Publication::Publiee]);
        $this->get(route('ecole.page.historique', $this->site->public_number))->assertOk()->assertSeeTextInOrder(['Frais de scolarité', 'repris de l’ancien site', 'Retiré de la page']);

        // NTanova le lit dans son historique, comme un geste de l'école, sans raison inventée.
        $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
        $this->get(route('admin.historique', ['origine' => 'ecole', 'site' => $this->site->id]))->assertOk()->assertSeeText('Frais de scolarité, repris de l’ancien site')
            ->assertSeeText($this->direction->user->name.' (école) l’a retiré de la page.')->assertDontSeeText('Pourquoi');
        $this->get(route('admin.historique', ['origine' => 'ntanova', 'site' => $this->site->id]))->assertOk()->assertDontSeeText('repris de l’ancien site');
    });

    test('qui ne peut pas retirer un accord sur les prix ne retire pas non plus l’ancien', function (string $cas) {
        $preuve = ($this->preuveEcole)();
        $personne = match ($cas) {
            'gestionnaire' => SchoolMembership::factory()->create(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'role' => RoleEcole::GestionnaireDePage])->user,
            'autre école' => SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->enRelecture()->create(['public_number' => 700504, 'public_slug' => 'autre']))->create()->user,
            'sans mandat' => User::factory()->create(),
        };
        $this->actingAs($personne)->get($this->prixEcole)->assertNotFound();
        ($this->retirerEcole)($preuve)->assertNotFound();
        expect(fn () => app(RetirerAncienneValeur::class)->parEcole($personne, SchoolMembership::query()->where('user_id', $personne->id)->value('id') ?? $this->direction->id, $this->site->id, $preuve))
            ->toThrow(Exception::class)
            ->and($this->prix->refresh()->retired_at)->toBeNull()->and(DB::table('publication_decisions')->count())->toBe(0);
    })->with(['gestionnaire', 'autre école', 'sans mandat']);

    test('un nouvel accord après le retrait paraît seul, et son retrait ne ramène rien', function () {
        $preuve = ($this->preuveEcole)();
        ($this->retirerEcole)($preuve)->assertSessionHasNoErrors();
        $formulaire = app(AccordDePublication::class)->preuve($this->site->fresh(), $this->direction->fresh(), RubriquePublique::Frais);
        $this->post($this->prixEcole, ['preuve' => $formulaire, 'accord' => '1', 'tarifs' => [['cycle' => 'primaire', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '18000', 'periode' => 'mois']]])->assertSessionHasNoErrors();
        $accord = PublicationAgreement::sole();
        foreach (['verifier', 'publier'] as $geste) {
            app(AccordDePublication::class)->traiter($this->fondateur, $accord->id, $geste, $accord->refresh()->revision);
        }
        $this->get($this->page)->assertOk()->assertSeeText(fcfa('18 000 FCFA'))->assertDontSeeText(fcfa('15 000 FCFA'));
        // L'onglet resté ouvert ne touche pas au nouveau prix.
        $this->actingAs($this->direction->user);
        ($this->retirerEcole)($preuve)->assertSessionHasErrors(['ancienne' => 'Ces anciens prix ne sont déjà plus sur la page. Rien d’autre n’a changé.']);
        $this->post(route('ecole.page.accords.retirer', [$this->site->public_number, 'frais', $accord]), ['revision' => $accord->refresh()->revision, 'retrait' => 'on'])->assertSessionHasNoErrors();
        $this->get($this->page)->assertOk()->assertDontSeeText('FCFA');
    });

    test('un prix changé depuis l’ouverture se relit, et la raison écrite par NTanova ne se lit jamais dans l’espace de l’école', function () {
        $preuve = ($this->preuveEcole)();
        CampusFee::factory()->for($this->site)->create(['cycle' => 'primaire', 'level_label' => 'CE1', 'minimum' => 12000, 'maximum' => 12000]);
        ($this->retirerEcole)($preuve)->assertSessionHasErrors(['ancienne' => 'La page a changé depuis l’ouverture de cet écran. Rien n’a été retiré. Relisez, puis recommencez.']);
        ($this->lireEcole)()->assertSeeText('Retirer ces prix');

        // Retiré par NTanova avant que l'école ait un compte.
        app(RetirerMandat::class)->handle($this->direction, 'Fin de mandat fictive.', $this->fondateur);
        ($this->retirer)('frais', 'Raison gardée en privé')->assertSessionHasNoErrors();
        $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
        ($this->lireEcole)()->assertDontSeeText('Raison gardée en privé');
        $this->get(route('ecole.page.historique', $this->site->public_number))->assertOk()->assertDontSeeText('Raison gardée en privé')->assertDontSeeText('repris de l’ancien site');
    });

    test('l’administration dit où l’école le fait, et nomme le site quand l’école en a plusieurs', function () {
        ($this->ouvrir)('frais')->assertSeeText('C’est à l’école de décider pour ce prix. Dans son espace, sa direction le retire depuis « Page publique », puis « Frais de scolarité ».')->assertDontSee('name="ancienne"', false);
        ($this->ouvrir)('telephone')->assertSeeText('Dans son espace, « Page publique » lui permet d’en demander le retrait urgent.');

        $this->site->forceFill(['label' => 'Rive'])->save();
        Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['label' => 'Plateau', 'public_number' => 700505, 'public_slug' => 'plateau']);
        ($this->ouvrir)('frais')->assertSeeText('Dans son espace, sa direction le retire depuis « Page publique » du site « Rive », puis « Frais de scolarité ».');
        ($this->ouvrir)('telephone')->assertSeeText('Dans son espace, « Page publique » du site « Rive » lui permet d’en demander le retrait urgent.');
    });

    test('un site suspendu ne compte pas, et deux sites du même nom se distinguent par leur numéro', function () {
        $this->site->forceFill(['label' => 'Rive'])->save();
        $autre = Campus::factory()->for($this->site->institution)->create(['label' => 'Rive', 'private_status' => 'suspendu']);
        ($this->ouvrir)('frais')->assertDontSeeText('du site');
        $autre->forceFill(['private_status' => 'ouvert'])->save();
        ($this->ouvrir)('frais')->assertSeeText('« Page publique » du site « Rive · nº 700503 »');
    });
});

describe('un accord donné par l’école, en ligne', function () {
    beforeEach(function () {
        $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
        $this->ecranEcole = fn (string $rubrique = 'frais'): string => route('ecole.page.accords.index', [$this->site->public_number, $rubrique]);
        $this->lireEcole = fn (string $rubrique = 'frais'): TestResponse => $this->actingAs($this->direction->user)->get(($this->ecranEcole)($rubrique))->assertOk();
        $this->donner = function (string $rubrique, array $contenu): PublicationAgreement {
            ($this->lireEcole)($rubrique);
            $preuve = app(AccordDePublication::class)->preuve($this->site->fresh(), $this->direction->fresh(), RubriquePublique::from($rubrique));
            $this->post(($this->ecranEcole)($rubrique), $contenu + ['preuve' => $preuve, 'accord' => '1'])->assertSessionHasNoErrors();

            return PublicationAgreement::query()->where('section', $rubrique)->latest('edition')->firstOrFail();
        };
        $this->publier = function (PublicationAgreement $accord): PublicationAgreement {
            foreach (['verifier', 'publier'] as $geste) {
                app(AccordDePublication::class)->traiter($this->fondateur, $accord->id, $geste, $accord->refresh()->revision);
            }

            return $accord->refresh();
        };
        $this->oterAccord = fn (PublicationAgreement $accord, ?int $revision = null): TestResponse => $this->actingAs($this->direction->user)->from(($this->ecranEcole)($accord->section->value))
            ->post(route('ecole.page.accords.retirer', [$this->site->public_number, $accord->section->value, $accord]), ['revision' => $revision ?? $accord->revision, 'retrait' => 'on']);
        $this->boutons = fn (string $rubrique = 'frais'): array => array_map(fn ($bouton): string => trim($bouton->textContent),
            iterator_to_array(HTMLDocument::createFromString(($this->lireEcole)($rubrique)->getContent(), LIBXML_NOERROR)->querySelectorAll('form:has([name=retrait]) button')));
        $this->grille = fn (int ...$montants): array => ['tarifs' => array_map(fn (int $montant): array => ['cycle' => 'primaire', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => (string) $montant, 'periode' => 'mois'], $montants)];
    });

    test('le prix se lit et se retire en haut, une seule fois, et la réponse dit que la page reste', function () {
        $accord = ($this->publier)(($this->donner)('frais', ($this->grille)(18000)));
        ($this->lireEcole)()->assertSeeTextInOrder(['Aujourd’hui en ligne', fcfa('18 000 FCFA'), 'Publication autorisée le 23 décembre 2026', 'Retirer ce prix de votre page', 'Je retire ce prix. Ma page, elle, reste en ligne.', 'Vos envois', fcfa('18 000 FCFA')])
            ->assertDontSeeText('repris de l’ancien site');
        expect(($this->boutons)())->toBe(['Retirer ce prix']);

        $avant = $accord->revision;
        ($this->oterAccord)($accord)->assertRedirect(($this->ecranEcole)())->assertSessionHas('status', 'Retiré. Ce prix n’est plus sur votre page. La page, elle, reste en ligne.');
        ($this->oterAccord)($accord, $avant)->assertRedirect(($this->ecranEcole)())->assertSessionHas('status', 'C’est déjà retiré. Ce prix n’est plus sur la page.');
        expect($accord->refresh()->revision)->toBe($avant + 1)->and(($this->boutons)())->toBe([]);
        ($this->lireEcole)()->assertDontSeeText('Aujourd’hui en ligne');
        $this->get($this->page)->assertOk()->assertDontSeeText('FCFA')->assertSee('tel:+242060000031');
    });

    test('plusieurs prix se retirent ensemble, et une nouvelle version en attente garde son geste dans le suivi', function () {
        $enLigne = ($this->publier)(($this->donner)('frais', ($this->grille)(18000, 19000)));
        $attente = ($this->donner)('frais', ($this->grille)(21000));
        expect(($this->boutons)())->toBe(['Retirer ces prix', 'Retirer cet envoi']);
        ($this->lireEcole)()->assertSeeText('Je retire cet envoi. Il n’est pas en ligne : rien ne quitte ma page.');

        ($this->oterAccord)($attente)->assertSessionHas('status', 'C’est retiré. Vos prix sont toujours là : corrigez-les, puis envoyez-les de nouveau.');
        $this->get($this->page)->assertOk()->assertSeeText(fcfa('18 000 FCFA'))->assertSeeText(fcfa('19 000 FCFA'));
        ($this->oterAccord)($enLigne)->assertSessionHas('status', 'Retiré. Ces prix ne sont plus sur votre page. La page, elle, reste en ligne.');
        $this->get($this->page)->assertOk()->assertDontSeeText('FCFA');
    });

    test('un accord arrivé à son dernier jour n’est plus dit en ligne', function () {
        ($this->publier)(($this->donner)('frais', ($this->grille)(18000) + ['fin' => '2026-12-24']));
        ($this->lireEcole)()->assertSeeText('Dernier jour autorisé : 24 décembre 2026');
        $this->travelTo(now()->addDays(2));
        ($this->lireEcole)()->assertDontSeeText('Aujourd’hui en ligne');
        expect(($this->boutons)())->toBe(['Retirer cet envoi']);
    });

    test('un retrait déjà fait par une autre personne, ou suivi d’un nouvel accord, ne se dit pas réussi', function () {
        $premier = ($this->publier)(($this->donner)('frais', ($this->grille)(18000)));
        $lue = $premier->revision;
        ($this->oterAccord)($premier)->assertSessionHasNoErrors();
        ($this->publier)(($this->donner)('frais', ($this->grille)(18000)));
        ($this->oterAccord)($premier, $lue)->assertConflict();
        $this->get($this->page)->assertOk()->assertSeeText(fcfa('18 000 FCFA'));

        $collegue = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
        $this->actingAs($collegue->user)->post(route('ecole.page.accords.retirer', [$this->site->public_number, 'frais', $premier]), ['revision' => $lue, 'retrait' => 'on'])->assertConflict();
    });

    test('le numéro se retire de la même façon, et l’écran dit ce que l’enseigne laisse sur la page', function (?string $enseigne, ?string $avant, string $apres, bool $reste) {
        $accord = ($this->publier)(($this->donner)('telephone', ['numero' => '+242 06 000 00 41']));
        $this->site->refresh()->forceFill(['signboard_phone' => $enseigne, 'surveyed_at' => now()])->save();
        $ecran = ($this->lireEcole)('telephone')->assertSeeTextInOrder(['Aujourd’hui en ligne', '+242 06 000 00 41', 'Donner mon accord']);
        $avant === null ? $ecran->assertDontSeeText('L’enseigne porte') : $ecran->assertSeeText($avant);
        expect(($this->boutons)('telephone'))->toBe(['Retirer ce numéro']);
        ($this->oterAccord)($accord)->assertSessionHas('status', $apres);
        $page = $this->get($this->page)->assertOk();
        $reste ? $page->assertSee('242060000041') : $page->assertDontSee('242060000041');
    })->with([
        'sans enseigne' => [null, null, 'Retiré. Ce numéro n’est plus sur votre page. La page, elle, reste en ligne.', false],
        'un autre numéro' => ['242060000042', 'L’enseigne porte un autre numéro, +242 06 000 00 42 : votre page le montrera à la place', 'Retiré. Ce numéro n’est plus sur votre page, qui reste en ligne. Elle montre maintenant le numéro de l’enseigne : +242 06 000 00 42.', false],
        'le même numéro' => ['242060000041', 'L’enseigne porte aussi ce numéro : il restera sur votre page', 'Accord retiré. Ce numéro reste sur votre page, comme numéro de l’enseigne. Pour l’ôter aussi, demandez son retrait urgent depuis « Page publique ».', true],
    ]);

    test('un numéro déjà masqué par un retrait urgent n’est pas dit en ligne', function () {
        ($this->publier)(($this->donner)('telephone', ['numero' => '+242 06 000 00 41']));
        (new CampusSectionProposal)->forceFill(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'author_id' => $this->direction->user_id, 'base_version' => 0,
            'section' => 'telephone', 'operation' => 'retirer', 'target_key' => '242060000041', 'urgent' => true, 'urgent_reason' => 'Numéro réattribué', 'status' => 'envoyee', 'payload' => ['numero' => '242060000041']])->save();
        $this->get($this->page)->assertOk()->assertDontSee('242060000041');
        ($this->lireEcole)('telephone')->assertDontSeeText('Aujourd’hui en ligne');
        expect(($this->boutons)('telephone'))->toBe(['Retirer cet envoi']);
    });

    test('l’historique de l’école dit quel prix ou quel numéro, et quand, à qui décide de cette information', function () {
        $ancien = HTMLDocument::createFromString(($this->lireEcole)()->getContent(), LIBXML_NOERROR)->querySelector('input[name="ancienne"]')->getAttribute('value');
        $this->post(route('ecole.page.accords.retirer-ancien-prix', $this->site->public_number), ['ancienne' => $ancien, 'retrait' => 'on'])->assertSessionHasNoErrors();
        $prix = ($this->publier)(($this->donner)('frais', ($this->grille)(18000)));
        $numero = ($this->publier)(($this->donner)('telephone', ['numero' => '+242 06 000 00 41']));
        $this->travelTo(now()->addDay());
        ($this->oterAccord)($prix)->assertSessionHasNoErrors();
        app(AccordDePublication::class)->traiter($this->fondateur, $numero->id, 'retirer', $numero->revision, 'Raison écrite par NTanova');

        $historique = route('ecole.page.historique', $this->site->public_number);
        $this->actingAs($this->direction->user)->get($historique)->assertOk()
            ->assertSeeTextInOrder(['repris de l’ancien site NTanova', fcfa('15 000 FCFA'), 'Retiré le 23/12/2026 10:00'])
            ->assertSeeTextInOrder(['Frais de scolarité', 'Accord retiré', fcfa('18 000 FCFA'), 'Accord donné le 23/12/2026', 'Retiré le 24/12/2026 10:00'])
            ->assertSeeTextInOrder(['Téléphone public', 'Accord retiré', '+242 06 000 00 41', 'Accord donné le 23/12/2026', 'Retiré le 24/12/2026 10:00'])
            ->assertDontSeeText('Raison écrite par NTanova');

        // Une personne qui prépare la page sans décider des prix ni du numéro garde ce qu'elle lisait : le geste, sans la valeur.
        $gestionnaire = SchoolMembership::factory()->create(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'role' => RoleEcole::GestionnaireDePage]);
        $lire = fn (): TestResponse => $this->actingAs($gestionnaire->user)->get($historique)->assertOk()->assertSeeText('Accord retiré')->assertSeeText('Retiré le 24/12/2026 10:00')->assertDontSeeText('Raison écrite par NTanova');
        $lire()->assertDontSeeText('FCFA')->assertDontSeeText('06 000 00 41');
        $gestionnaire->forceFill(['can_authorize_public_phone' => true])->save();
        $lire()->assertDontSeeText('FCFA')->assertSeeText('+242 06 000 00 41');
    });
});

test('un montant ne se coupe jamais, sur la page comme dans les espaces', function () {
    $this->prix->forceFill(['maximum' => 1250000, 'registration' => 2500, 'canteen' => 500, 'canteen_period' => 'jour'])->save();
    expect($this->prix->texte())->toContain("De 15\u{A0}000\u{A0}FCFA à 1\u{A0}250\u{A0}000\u{A0}FCFA", "Inscription 2\u{A0}500\u{A0}FCFA", "Cantine 500\u{A0}FCFA");
    $this->get($this->page)->assertOk()->assertSee("15\u{A0}000\u{A0}FCFA")->assertDontSee('15 000 FCFA');
    ($this->ouvrir)('frais')->assertSee("15\u{A0}000\u{A0}FCFA");
});
