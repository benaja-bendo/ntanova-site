<?php

use App\Actions\Pages\ConstaterAccord;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

require_once dirname(__DIR__).'/Admin/demandes.php';

/*
 * Une école sans compte a dit oui au téléphone : le fondateur habilité note cet accord daté, relit ce que verront
 * les familles, puis publie seul. Dès qu'une personne représente l'école, c'est elle qui répond.
 */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 23)->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'atelier', 'public_number' => 700306, 'city' => 'Ouesso']);
    $this->site->institution->update(['name' => 'Atelier des métiers fictif']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'technique']);
    $this->page = $this->site->adressePublique().'/';
    $this->fondateur = agentInterne('fondateur');
    $this->ntanova = fn (?User $agent = null) => $this->actingAs($agent ?? $this->fondateur)->withSession(preuveDeSecondFacteur($agent ?? $this->fondateur));

    $this->tarif = ['cycle' => 'technique', 'annee' => '2026-2027', 'mode' => 'exact', 'montant' => '25000', 'periode' => 'mois'];
    $this->oui = ['accord' => '1', 'accord_le' => '2026-12-22', 'accord_qui' => 'directeur', 'accord_canal' => 'appel',
        'nom' => 'Madame Exemple', 'trace' => 'Message vocal gardé'];
    $this->ecran = fn (string $rubrique = 'frais'): string => route('admin.accords.site', [$this->site, $rubrique]);
    $this->noter = function (string $rubrique = 'frais', array $champs = [], ?User $agent = null): TestResponse {
        ($this->ntanova)($agent);
        $contenu = $rubrique === 'frais' ? ['tarifs' => [$this->tarif]] : ['numero' => '+242 06 000 00 21'];
        $champs = $champs + $this->oui + $contenu + ['preuve' => preuveDAccord($this->get(($this->ecran)($rubrique)))];

        return $this->from(($this->ecran)($rubrique))->post(($this->ecran)($rubrique), $champs);
    };
    $this->traiter = function (PublicationAgreement $item, string $geste, array $champs = [], ?User $agent = null): TestResponse {
        ($this->ntanova)($agent);

        return $this->from(($this->ecran)($item->section->value))->post(route('admin.accords.traiter', $item), $champs + ['geste' => $geste, 'revision' => $item->fresh()->revision]);
    };
    $this->enLigne = function (string $rubrique = 'frais', array $champs = []): PublicationAgreement {
        ($this->noter)($rubrique, $champs)->assertSessionHasNoErrors();
        $item = PublicationAgreement::query()->where('section', $rubrique)->latest('edition')->firstOrFail();
        ($this->traiter)($item, 'publier')->assertSessionHasNoErrors();

        return $item->refresh();
    };
    $this->ouvrirCompte = fn (): SchoolMembership => SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->ecole = fn (string $rubrique = 'frais'): string => route('ecole.page.accords.index', [$this->site->public_number, $rubrique]);
    $this->confirmer = fn (PublicationAgreement $item, User $compte): TestResponse => $this->actingAs($compte)->from(($this->ecole)($item->section->value))
        ->post(route('ecole.page.accords.confirmer', [$this->site->public_number, $item->section->value, $item]), ['revision' => $item->fresh()->revision]);
});

/** Ce que le formulaire a lié à la version lue ; vide quand l'écran n'en propose pas. */
function preuveDAccord(TestResponse $reponse): string
{
    return HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR)->querySelector('input[name="preuve"]')?->getAttribute('value') ?? str_repeat('0', 64);
}

test('le fondateur note les prix d’une école sans compte, relit, puis publie : la page, le budget et les questions en tiennent compte', function () {
    ($this->ntanova)()->get(route('admin.accords', ['ecole' => 'metiers fictif']))->assertOk()
        ->assertSeeText('Noter un accord reçu')->assertSee(($this->ecran)('frais'))->assertSee(($this->ecran)('telephone'));
    $vide = $this->get(($this->ecran)('frais'))->assertOk();
    $formulaire = HTMLDocument::createFromString($vide->getContent(), LIBXML_NOERROR);
    // Rien de ce que l'école doit dire n'est rempli d'avance ; son seul niveau, si.
    expect($formulaire->querySelector('input[name="accord_le"]')->getAttribute('value'))->toBeEmpty()
        ->and($formulaire->querySelector('input[name="accord"]')->hasAttribute('checked'))->toBeFalse()
        ->and($formulaire->querySelector('select[name="accord_qui"] option[selected]'))->toBeNull()
        ->and($formulaire->querySelector('select[name="tarifs[0][cycle]"] option[selected]')?->getAttribute('value'))->toBe('technique');

    ($this->noter)()->assertRedirect()->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    expect($item->only(['source', 'status', 'membership_id', 'author_id', 'verified_by', 'published_by']))->toBe([
        'source' => 'ntanova', 'status' => 'verifie', 'membership_id' => null, 'author_id' => $this->fondateur->id,
        'verified_by' => $this->fondateur->id, 'published_by' => null,
    ])->and($item->agreed_at->timezone('Africa/Brazzaville')->toDateString())->toBe('2026-12-22');
    $this->get(($this->ecran)('frais'))->assertOk()
        ->assertSeeTextInOrder(['Ce que verront les familles', fcfa('25 000 FCFA par mois'), 'Publication autorisée le 22 décembre 2026', 'Publier', 'Gardé en privé', 'Direction', 'Appel', 'Madame Exemple', 'Message vocal gardé']);
    $this->get($this->page)->assertOk()->assertDontSeeText(fcfa('25 000 FCFA'))->assertSeeText('Quels frais faut-il prévoir');

    ($this->traiter)($item, 'publier')->assertRedirect(($this->ecran)('frais'))->assertSessionHasNoErrors();
    $html = $this->get($this->page)->assertOk()->assertSeeTextInOrder(['Frais de scolarité', fcfa('25 000 FCFA par mois'), 'Publication autorisée le 22 décembre 2026'])
        ->assertDontSeeText('Quels frais faut-il prévoir')->assertDontSee('Madame Exemple')->assertDontSee('Message vocal')->getContent();
    $this->get('/ecoles?frais=15000-30000')->assertOk()->assertSeeText('Atelier des métiers fictif');
    $this->get('/ecoles?frais=0-15000')->assertOk()->assertDontSeeText('Atelier des métiers fictif');

    Http::fake(['*' => Http::response($html)]);
    config(['app.url' => 'http://localhost']);
    expect(app(ConstaterAccord::class)->handle($item->refresh()))->toBeTrue()
        ->and(Activity::query()->get()->toJson())->not->toContain('Madame Exemple')->not->toContain('Message vocal')->not->toContain('25000');
});

test('un numéro noté paraît avec sa date, sans reprendre celui de l’enseigne, et se retire tout de suite', function () {
    $this->site->forceFill(['signboard_phone' => '242060000021', 'surveyed_at' => now()])->save();
    ($this->ntanova)()->get(($this->ecran)('telephone'))->assertOk()->assertDontSee('value="+242', false)->assertDontSee('value="242', false);
    $item = ($this->enLigne)('telephone', ['numero' => '06 000 00 21']);
    expect($item->payload['numero'])->toBe('242060000021');
    $this->get($this->page)->assertOk()->assertSee('tel:+242060000021')->assertSeeText('+242 06 000 00 21')->assertSeeText('Publication autorisée le 22 décembre 2026');

    ($this->traiter)($item, 'retirer', ['motif' => ''])->assertSessionHasErrors('motif');
    expect($item->refresh()->closed_at)->toBeNull();
    // Le même numéro est peint sur l'enseigne : sans le dire, il reviendrait aussitôt.
    $this->get(($this->ecran)('telephone'))->assertOk()->assertSeeText('Masquer ce numéro partout, même relevé sur l’enseigne')
        // Le retrait passe avant le long formulaire.
        ->assertSeeTextInOrder(['Aujourd’hui en ligne', 'Retirer cet accord', 'Noter l’accord de l’école']);
    ($this->traiter)($item, 'retirer', ['motif' => 'L’école a changé de numéro', 'partout' => '1'])->assertRedirect(($this->ecran)('telephone'))->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertDontSee('242060000021')->assertDontSeeText('changé de numéro');
    expect($item->refresh()->only(['status', 'closed_by', 'answer']))->toBe(['status' => 'retire', 'closed_by' => $this->fondateur->id, 'answer' => 'L’école a changé de numéro']);
});

test('sans cocher « tout masquer », un retrait ne touche que l’accord : l’enseigne garde sa provenance', function () {
    $this->site->forceFill(['signboard_phone' => '242060000021', 'surveyed_at' => now()])->save();
    $item = ($this->enLigne)('telephone');
    ($this->traiter)($item, 'retirer', ['motif' => 'Accord retiré'])->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertSee('tel:+242060000021')->assertSeeText('Numéro relevé sur l’enseigne')->assertDontSeeText('Publication autorisée le');
});

test('la case « tout masquer » ne se propose pas là où elle n’agirait pas', function () {
    $this->site->forceFill(['signboard_phone' => '242060000021', 'surveyed_at' => now()])->save();
    $mandat = ($this->ouvrirCompte)();
    PublicationAgreement::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $mandat->id, 'payload' => ['numero' => '242060000021'],
        'status' => 'diffuse', 'verified_by' => $this->fondateur->id, 'verified_at' => now(), 'published_by' => $this->fondateur->id, 'published_at' => now()]);
    ($this->ntanova)()->get(($this->ecran)('telephone'))->assertOk()->assertSeeText('Retirer cet accord')->assertDontSeeText('Masquer ce numéro partout');
});

test('le retrait urgent masque aussi un numéro noté par NTanova', function () {
    ($this->enLigne)('telephone');
    ($this->ntanova)()->post(route('admin.rubriques.retrait-urgent', $this->site), ['rubrique' => 'telephone', 'cible' => '242060000021', 'motif' => 'Numéro réattribué'])->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertDontSee('242060000021');
    // Le même numéro ne repart pas tant que ce retrait est ouvert.
    ($this->noter)('telephone')->assertSessionHasNoErrors();
    ($this->traiter)(PublicationAgreement::query()->where('edition', 2)->sole(), 'publier')->assertSessionHasErrors('demande');
});

test('rien ne s’enregistre sans l’accord daté de l’école, et la saisie revient entière', function (array $champs, string $erreur) {
    ($this->noter)('frais', $champs)->assertRedirect(($this->ecran)('frais'))->assertSessionHasErrors($erreur);
    expect(PublicationAgreement::query()->count())->toBe(0);
    $this->get(($this->ecran)('frais'))->assertOk()->assertSee('value="25000"', false)->assertSee('Madame Exemple');
})->with([
    'case non cochée' => [['accord' => null], 'accord'],
    'jour absent' => [['accord_le' => ''], 'accord_le'],
    'jour à venir' => [['accord_le' => '2026-12-24'], 'accord_le'],
    'fonction absente' => [['accord_qui' => ''], 'accord_qui'],
    'moyen inconnu' => [['accord_canal' => 'espace_ecole'], 'accord_canal'],
    'dernier jour passé' => [['fin' => '2026-12-22'], 'fin'],
]);

test('une grille se complète ligne par ligne sans rien perdre, et repart de celle en ligne', function () {
    ($this->noter)('frais', ['geste' => 'ajouter', 'accord' => null, 'accord_le' => ''])->assertRedirect()->assertSessionHasNoErrors();
    $this->get(($this->ecran)('frais'))->assertOk()->assertSeeText('Tarif 2')->assertSee('value="25000"', false)->assertSee('Madame Exemple');
    ($this->noter)('frais', ['geste' => 'enlever', 'tarifs' => [$this->tarif, []]])->assertRedirect();
    $this->get(($this->ecran)('frais'))->assertOk()->assertDontSeeText('Tarif 2')->assertSee('value="25000"', false);
    expect(PublicationAgreement::query()->count())->toBe(0);

    ($this->noter)('frais', ['tarifs' => [$this->tarif, ['montant' => '-3'] + $this->tarif]])->assertSessionHasErrors('tarifs.1.montant');
    ($this->noter)('frais', ['tarifs' => [['mode' => 'fourchette', 'montant' => '30000', 'maximum' => '20000'] + $this->tarif]])
        ->assertSessionHasErrors(['tarifs.0.maximum' => 'Le maximum doit être plus grand que le minimum.']);
    ($this->enLigne)('frais', ['tarifs' => [$this->tarif, ['montant' => '40000', 'periode' => 'trimestre'] + $this->tarif]]);
    $this->get(($this->ecran)('frais'))->assertOk()->assertDontSee('value="40000"', false);
    $this->get(($this->ecran)('frais').'?base=enligne')->assertOk()->assertSee('value="25000"', false)->assertSee('value="40000"', false);
});

test('l’aperçu dit ce qui quittera la page, et la nouvelle grille remplace toute l’ancienne', function () {
    CampusFee::factory()->create(['campus_id' => $this->site->id, 'cycle' => 'technique', 'level_label' => 'Couture', 'minimum' => 12000, 'maximum' => 12000]);
    $this->get($this->page)->assertSeeText(fcfa('12 000 FCFA par mois'));
    ($this->noter)()->assertSessionHasNoErrors();
    $this->get(($this->ecran)('frais'))->assertOk()
        ->assertSeeTextInOrder(['Aujourd’hui sur la page', fcfa('12 000 FCFA par mois'), 'Après la publication', fcfa('25 000 FCFA par mois'), '1 tarif ne figurera plus sur la page']);
    $premier = PublicationAgreement::sole();
    ($this->traiter)($premier, 'publier')->assertSessionHasNoErrors();
    $this->get($this->page)->assertSeeText(fcfa('25 000 FCFA par mois'))->assertDontSeeText(fcfa('12 000 FCFA'));

    // Un montant qui change n'est pas un tarif qui disparaît.
    ($this->noter)('frais', ['tarifs' => [['montant' => '30000'] + $this->tarif]])->assertSessionHasNoErrors();
    $this->get(($this->ecran)('frais'))->assertSeeTextInOrder([fcfa('25 000 FCFA par mois'), 'Après la publication', fcfa('30 000 FCFA par mois')])->assertDontSeeText('ne figurera plus');
    // Le bouton qui publie attend trois secondes après une publication, ici comme sur les autres demandes.
    $this->travel(4)->seconds();
    $second = ($this->enLigne)('frais', ['tarifs' => [['montant' => '30000'] + $this->tarif]]);
    expect($premier->refresh()->status)->toBe('remplace')->and($second->edition)->toBe(2);
    $this->get($this->page)->assertSeeText(fcfa('30 000 FCFA par mois'))->assertDontSeeText(fcfa('25 000 FCFA'));
});

test('corriger remplace la version en attente, annuler la ferme, un deuxième appui ne refait rien', function () {
    ($this->ntanova)();
    $preuve = preuveDAccord($this->get(($this->ecran)('frais')));
    ($this->noter)('frais', compact('preuve'))->assertSessionHasNoErrors();
    ($this->noter)('frais', compact('preuve'))->assertSessionHasNoErrors();
    $premier = PublicationAgreement::sole();
    // Une fenêtre restée ouverte n'écrase pas ce qui a été noté depuis.
    ($this->noter)('frais', ['tarifs' => [['montant' => '99000'] + $this->tarif]] + compact('preuve'))->assertSessionHasErrors('accord');

    $this->get(($this->ecran)('frais'))->assertOk();
    ($this->noter)('frais', ['tarifs' => [['montant' => '26000'] + $this->tarif]])->assertSessionHasNoErrors();
    $second = PublicationAgreement::query()->where('edition', 2)->sole();
    expect($premier->refresh()->status)->toBe('remplace')->and($second->status)->toBe('verifie');
    ($this->traiter)($premier, 'publier')->assertSessionHasErrors('demande');
    ($this->traiter)($second, 'annuler')->assertSessionHasNoErrors();
    expect($second->refresh()->status)->toBe('retire');
    $this->get(($this->ecran)('frais'))->assertOk()->assertSeeText('Annulé avant publication');

    ($this->noter)()->assertSessionHasNoErrors();
    $troisieme = PublicationAgreement::query()->where('edition', 3)->sole();
    foreach ([1, 2] as $appui) {
        $this->travel(4)->seconds();
        ($this->traiter)($troisieme, 'publier', ['revision' => 1])->assertSessionHasNoErrors();
    }
    expect($troisieme->refresh()->only(['status', 'revision']))->toBe(['status' => 'diffuse', 'revision' => 2])
        ->and(Activity::query()->where('event', 'publier')->count())->toBe(1);
});

test('un accord arrivé à son dernier jour ne se publie plus et quitte la page', function () {
    ($this->noter)('frais', ['fin' => '2026-12-23'])->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    $this->travel(1)->days();
    ($this->traiter)($item, 'publier')->assertSessionHasErrors('demande');
    $this->travelBack();
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 23)->setTime(10, 0));
    ($this->traiter)($item, 'publier')->assertSessionHasNoErrors();
    $this->get($this->page)->assertSeeText(fcfa('25 000 FCFA par mois'));
    $this->travel(1)->days();
    $this->get($this->page)->assertDontSeeText(fcfa('25 000 FCFA'));
    $this->get('/ecoles?frais=15000-30000')->assertDontSeeText('Atelier des métiers fictif');
});

test('seul le fondateur habilité note et publie', function (string $role) {
    $agent = agentInterne($role);
    ($this->noter)('frais', [], $agent)->assertForbidden();
    ($this->noter)()->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    ($this->traiter)($item, 'publier', [], $agent)->assertForbidden();
    ($this->traiter)($item, 'annuler', [], $agent)->assertForbidden();
    ($this->ntanova)($agent);
    $this->get(($this->ecran)('frais'))->assertDontSee('Madame Exemple')->assertDontSee('Message vocal');
    expect($item->refresh()->status)->toBe('verifie');
})->with(['administrateur', 'publication', 'decideur']);

test('une école représentée ou pas encore publiée se refuse à l’adresse même', function () {
    ($this->ouvrirCompte)();
    ($this->ntanova)()->get(($this->ecran)('frais'))->assertOk()->assertSeeText('Cette école a un compte')->assertDontSee('name="preuve"', false);
    $this->get(route('admin.accords', ['ecole' => '700306']))->assertOk()->assertSeeText('Cette école a un compte')->assertDontSee(($this->ecran)('frais'));
    ($this->noter)()->assertSessionHasErrors('representation');

    $this->site = Campus::factory()->brouillon()->create();
    ($this->ntanova)()->get(($this->ecran)('frais'))->assertOk()->assertSeeText('Publie d’abord la page de cette école');
    ($this->noter)()->assertSessionHasErrors('representation');
    expect(PublicationAgreement::query()->count())->toBe(0);
});

test('l’école qui ouvre un compte voit l’accord en ligne sans le nom ni la preuve, puis le confirme', function () {
    $item = ($this->enLigne)();
    $mandat = ($this->ouvrirCompte)();
    $this->get($this->page)->assertSeeText(fcfa('25 000 FCFA par mois'));

    $this->actingAs($mandat->user)->get(route('ecole.page.espace', $this->site->public_number))->assertOk()
        ->assertSeeTextInOrder(['À confirmer', 'Frais de scolarité', 'Page publique'])->assertSee(($this->ecole)('frais'));
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertOk()
        ->assertSeeTextInOrder(['À confirmer (1)', fcfa('25 000 FCFA par mois'), '22 décembre 2026', 'Direction', 'Appel', 'Confirmer cet accord'])
        ->assertDontSee('Madame Exemple')->assertDontSee('Message vocal')->assertDontSee($this->fondateur->email);
    $this->get(($this->ecole)('frais'))->assertOk()->assertSeeText('Confirmer cet accord')->assertDontSee('Madame Exemple')->assertDontSee('Message vocal');
    $this->get(route('ecole.page.historique', $this->site->public_number))->assertOk()->assertDontSee('Madame Exemple');

    $revision = $item->revision;
    ($this->confirmer)($item, $mandat->user)->assertRedirect(($this->ecole)('frais'))->assertSessionHasNoErrors();
    $item->refresh();
    expect($item->only(['status', 'membership_id', 'membership_revision', 'revision']))->toBe([
        'status' => 'diffuse', 'membership_id' => $mandat->id, 'membership_revision' => $mandat->revision, 'revision' => $revision + 1,
    ])->and($item->confirmed_at)->not->toBeNull()->and($item->intact())->toBeTrue();
    $this->post(route('ecole.page.accords.confirmer', [$this->site->public_number, 'frais', $item]), ['revision' => $revision])->assertSessionHasNoErrors();
    expect($item->refresh()->revision)->toBe($revision + 1);
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->assertDontSeeText('À confirmer (');
    $this->get($this->page)->assertSeeText(fcfa('25 000 FCFA par mois'))->assertSeeText('Publication autorisée le 22 décembre 2026');

    // NTanova garde le retrait immédiat, même sur ce que l'école a confirmé, et l'école en lit la raison.
    ($this->traiter)($item, 'retirer', ['motif' => 'Prix changés, dit au téléphone'])->assertSessionHasNoErrors();
    $this->get($this->page)->assertDontSeeText(fcfa('25 000 FCFA'));
    $this->actingAs($mandat->user)->get(($this->ecole)('frais'))->assertOk()->assertSeeText('Prix changés, dit au téléphone');
});

test('l’école retire elle-même ce que NTanova avait noté', function () {
    $item = ($this->enLigne)('telephone');
    $mandat = ($this->ouvrirCompte)();
    $this->actingAs($mandat->user)->post(route('ecole.page.accords.retirer', [$this->site->public_number, 'telephone', $item]), ['revision' => $item->revision, 'retrait' => '1'])->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'closed_by']))->toBe(['status' => 'retire', 'closed_by' => $mandat->user_id]);
    $this->get($this->page)->assertDontSee('242060000021');
});

test('un accord noté mais pas publié attend l’école dès qu’elle a un compte, puis paraît', function () {
    ($this->noter)()->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    $mandat = ($this->ouvrirCompte)();
    ($this->traiter)($item, 'publier')->assertSessionHasErrors(['demande' => 'Cette école a un compte : c’est à elle de confirmer.']);
    $this->get(($this->ecran)('frais'))->assertOk()->assertDontSeeText('Publier')->assertSeeText('À confirmer par l’école');
    $this->get(route('admin'))->assertOk()->assertSeeText('À confirmer par l’école : 1')->assertDontSee('data-demande="accords.', false);

    // Un compte qui n'a pas ce droit ne répond pas ; la personne qui a noté l'accord non plus.
    $gestionnaire = SchoolMembership::factory()->gestionnaire($this->site)->create();
    ($this->confirmer)($item, $gestionnaire->user)->assertNotFound();
    $double = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->for($this->fondateur)->create();
    ($this->confirmer)($item, $this->fondateur)->assertForbidden();
    $double->delete();

    ($this->confirmer)($item, $mandat->user)->assertSessionHasNoErrors();
    $this->get($this->page)->assertDontSeeText(fcfa('25 000 FCFA'));
    ($this->traiter)($item, 'publier')->assertSessionHasNoErrors();
    $this->get($this->page)->assertSeeText(fcfa('25 000 FCFA par mois'));
});

test('un accès retiré après la confirmation arrête la publication', function (Closure $changer) {
    ($this->noter)()->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    $mandat = ($this->ouvrirCompte)();
    ($this->confirmer)($item, $mandat->user)->assertSessionHasNoErrors();
    $changer($mandat);
    ($this->traiter)($item, 'publier')->assertSessionHasErrors('demande');
    expect($item->refresh()->status)->toBe('verifie');
    // L'impasse a une sortie : retirer cet accord, puis en noter un autre.
    ($this->traiter)($item, 'retirer', ['motif' => 'Accès retiré'])->assertSessionHasNoErrors();
})->with([
    'mandat retiré' => [fn (SchoolMembership $mandat) => $mandat->forceFill(['status' => StatutMandat::Retire, 'revoked_at' => now(), 'revision' => $mandat->revision + 1])->save()],
    'mandat modifié' => [fn (SchoolMembership $mandat) => $mandat->forceFill(['revision' => $mandat->revision + 1])->save()],
]);

test('l’historique et la liste disent d’où vient l’accord', function () {
    $item = ($this->enLigne)();
    ($this->ntanova)()->get(route('admin.accords'))->assertOk()->assertSeeText('Atelier des métiers fictif')->assertSeeTextInOrder(['Qui a dit oui', 'À quoi', 'Montrer ses prix aux familles', 'Quand', 'Le 22 décembre 2026', 'Noté par NTanova'])
        ->assertDontSeeText('dans l’espace école')->assertDontSee('Madame Exemple');
    $this->get(route('admin.historique', ['circuit' => 'accords', 'origine' => 'ntanova']))->assertOk()->assertSeeText('(NTanova) a noté l’accord de l’école, puis a publié.')->assertSee(($this->ecran)('frais'));
    $this->get(route('admin.historique', ['circuit' => 'accords', 'origine' => 'ecole']))->assertOk()->assertSeeText('Aucun changement');
    ($this->confirmer)($item, ($this->ouvrirCompte)()->user);
    ($this->ntanova)()->get(route('admin.historique', ['circuit' => 'accords']))->assertOk()->assertSeeText('(NTanova) a noté l’accord de l’école. L’école a confirmé.');
});

test('la base refuse un accord noté sans preuve privée et garde les deux personnes d’un accord d’école', function () {
    $item = ($this->enLigne)();
    refuseParLaBase(fn () => DB::table('publication_agreements')->where('id', $item->id)->update(['evidence' => null]));
    refuseParLaBase(fn () => DB::table('publication_agreements')->where('id', $item->id)->update(['confirmed_at' => now()]));
    $autre = PublicationAgreement::factory()->create();
    refuseParLaBase(fn () => DB::table('publication_agreements')->where('id', $autre->id)->update(['verified_by' => $autre->author_id, 'verified_at' => now(), 'status' => 'verifie']));
    refuseParLaBase(fn () => DB::table('publication_agreements')->where('id', $autre->id)->update(['membership_id' => null]));
});

test('un numéro déjà masqué n’est plus dit en ligne, et l’obstacle nomme le site d’une école qui en a plusieurs', function () {
    $item = ($this->enLigne)('telephone');
    $this->get(($this->ecran)('telephone'))->assertOk()->assertSeeText('Aujourd’hui en ligne');
    // Une personne masque ce numéro en urgence ; la deuxième décision n'est pas encore prise.
    retraitUrgent('envoyee', ['site' => $this->site, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null, 'author_id' => User::factory()->create()->id,
        'target_key' => '242060000021', 'payload' => ['numero' => '242060000021']]);
    expect($item->fresh()->closed_at)->toBeNull();
    $this->get(($this->ecran)('telephone'))->assertOk()->assertDontSeeText('Aujourd’hui en ligne')->assertSeeText('Ce numéro n’est plus sur la page');

    ($this->ouvrirCompte)();
    $this->site->update(['label' => 'Site du port']);
    $this->get(($this->ecran)('frais'))->assertOk()->assertDontSeeText('« Site du port »');
    Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['public_slug' => 'atelier-2', 'public_number' => 700307, 'city' => 'Ouesso', 'label' => 'Site du marché']);
    $this->get(($this->ecran)('frais'))->assertOk()->assertSeeText('« Site du port »');
});
