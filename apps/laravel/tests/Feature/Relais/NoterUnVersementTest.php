<?php

use App\Actions\Relais\BilanDesRelais;
use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2026-12-26 10:00:00');
    Role::Relais->preparer();
    $this->agent = agentInterne('fondateur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    $this->lou = User::factory()->create(['name' => 'Lou Terrain']);
    $this->lou->assignRole(Role::Relais->value);
    $this->page = route('admin.relais.voir', $this->lou);
    $this->paie = app(GererPaieRelais::class);
    $this->gagner = fn (int $montant): RelayPayoutCredit => $this->paie->ajouterGain($this->agent, ['relay_id' => $this->lou->id, 'amount_xaf' => $montant, 'earned_on' => '2026-12-20', 'reason' => 'Travail fictif']);
    $this->champs = fn (string $montant, array $plus = []): array => ['relay_id' => $this->lou->id, 'amount_xaf' => $montant, 'paid_on' => '2026-12-26'] + $plus;
    $this->envoyer = fn (array $champs) => $this->from($this->page)->followingRedirects()->post(route('admin.paie.versements.enregistrer'), $champs)->assertOk();
    // Ce que la page de confirmation renverra, tel qu'elle l'écrit.
    $this->lireCaches = function ($page, string $formulaire): array {
        $champs = [];
        foreach (HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll($formulaire.' input[type=hidden]') as $champ) {
            $champs[$champ->getAttribute('name')] = $champ->getAttribute('value');
        }

        return $champs;
    };
    $this->caches = fn ($page): array => ($this->lireCaches)($page, '#versement') + ['confirme' => '1'];
    // Le formulaire d'un gain, tel qu'un onglet ouvert maintenant l'enverra.
    $this->ongletDuGain = fn (string $montant, string $travail): array => ['amount_xaf' => $montant, 'earned_on' => '2026-12-20', 'reason' => $travail]
        + ($this->lireCaches)($this->get($this->page)->assertOk(), 'form[action$="/gains"]');
    $this->ajouter = fn (array $champs) => $this->from($this->page)->followingRedirects()->post(route('admin.paie.gains.ajouter'), $champs)->assertOk();
});

it('redit le montant, le jour et ce qu’il restera avant de noter', function () {
    ($this->gagner)(3500);
    $page = ($this->envoyer)(($this->champs)('2 000'))->assertSeeText("2\u{A0}000\u{A0}FCFA à Lou Terrain, le 26 décembre 2026.")->assertSeeText("Il restera 1\u{A0}500\u{A0}FCFA.");
    $this->assertDatabaseCount('relay_payout_transfers', 0);

    ($this->envoyer)($confirme = ($this->caches)($page))->assertSeeText("2\u{A0}000\u{A0}FCFA versés le 26 décembre 2026, c’est noté.");
    expect($this->paie->solde($this->lou->id))->toBe(['gagne' => 3500, 'verse' => 2000, 'solde' => 1500]);

    // Le même bouton touché deux fois : un seul versement, et la même réponse.
    ($this->envoyer)($confirme)->assertSeeText('c’est noté.');
    $this->assertDatabaseCount('relay_payout_transfers', 1);

    // Une fois annulé, le même formulaire ne le note pas de nouveau en silence.
    $this->paie->annulerVersement($this->agent, RelayPayoutTransfer::sole()->id, 'Erreur de numéro');
    ($this->envoyer)($confirme)->assertSeeText('Ce formulaire a déjà servi');
    $this->assertDatabaseCount('relay_payout_transfers', 1);
});

it('la relecture redit le numéro de transaction saisi, et rien quand il manque', function () {
    ($this->gagner)(3500);
    ($this->envoyer)(($this->champs)('2000', ['reference' => 'TEST-001']))->assertSeeText('Numéro de la transaction : TEST-001');
    ($this->envoyer)(($this->champs)('2000'))->assertSeeText('Confirmer ce versement')->assertDontSeeText('Numéro de la transaction');
});

it('refuse plus que le reste, et garde la saisie', function () {
    ($this->gagner)(1500);
    foreach ([['5000', "Il reste 1\u{A0}500\u{A0}FCFA à verser : tu ne peux pas noter plus."], ['0', 'plus grand que zéro'], ['2.000', 'sans point ni virgule']] as [$montant, $phrase]) {
        $page = ($this->envoyer)(($this->champs)($montant))->assertSeeText($phrase)->assertSee('value="'.$montant.'"', false);
        expect(substr_count($page->getContent(), e($phrase)))->toBe(1);
    }
    ($this->envoyer)(['paid_on' => '2026-12-27'] + ($this->champs)('500'))->assertSeeText('ne peut pas être dans le futur')->assertSee('value="500"', false);
    $this->assertDatabaseCount('relay_payout_transfers', 0);
});

it('un reste qui change pendant la lecture se relit, et « Modifier » garde la saisie', function () {
    ($this->gagner)(3500);
    $confirme = ($this->caches)(($this->envoyer)(($this->champs)('2000')));
    ($this->gagner)(500);
    ($this->envoyer)($confirme)->assertSeeText("Le reste a changé pendant ta lecture : il est de 4\u{A0}000\u{A0}FCFA.")->assertSee('value="2000"', false);
    ($this->envoyer)(['modifier' => '1'] + array_diff_key($confirme, ['confirme' => 1]))->assertSeeText('Noter un versement')->assertSee('value="2000"', false);
    $this->assertDatabaseCount('relay_payout_transfers', 0);
});

it('prévient quand le même montant est déjà noté pour ce jour', function () {
    ($this->gagner)(3500);
    ($this->envoyer)(($this->champs)('1000'))->assertDontSeeText('Tu as déjà noté ce montant');
    $this->paie->enregistrerVersement($this->agent, ($this->champs)('1000'));
    ($this->envoyer)(($this->champs)('1000'))->assertSeeText('Tu as déjà noté ce montant');
});

it('une erreur s’annule avec une raison ; la ligne reste, barrée, et le reste revient', function () {
    $gain = ($this->gagner)(3500);
    $versement = $this->paie->enregistrerVersement($this->agent, ($this->champs)('2000'));
    $annuler = fn (string $motif) => $this->from($this->page)->followingRedirects()->post(route('admin.paie.versements.annuler', $versement), ['motif' => $motif, 'ecriture' => $versement->id]);

    $annuler('')->assertSeeText('Écris la raison');
    expect($versement->refresh()->cancelled_at)->toBeNull();
    // Le gain est déjà versé en partie : on n'annule pas un argent parti.
    $this->from($this->page)->followingRedirects()->post(route('admin.paie.gains.annuler', $gain), ['motif' => 'Doublon', 'ecriture' => $gain->id])->assertSeeText('Annule d’abord le versement correspondant');

    $page = $annuler('Parti au mauvais numéro')->assertSeeText('Parti au mauvais numéro');
    expect(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll('.annulee s')->length)->toBe(1)
        ->and($this->paie->solde($this->lou->id)['solde'])->toBe(3500);
    // Un second appui ne change rien, ni la première raison.
    $annuler('Autre raison')->assertOk();
    expect($versement->refresh()->cancel_reason)->toBe('Parti au mauvais numéro');
});

it('un gain hors de l’application s’ajoute une seule fois, et jamais à la place d’un relevé', function () {
    $champs = ['relay_id' => $this->lou->id, 'amount_xaf' => '1 500', 'earned_on' => '2026-12-20', 'reason' => 'Trois contacts', 'envoi' => (string) Str::uuid7(), 'kind' => 'releve', 'source_id' => (string) Str::uuid7()];
    foreach ([1, 2] as $_) {
        $this->from($this->page)->post(route('admin.paie.gains.ajouter'), $champs)->assertRedirect($this->page)->assertSessionHasNoErrors();
    }
    expect(RelayPayoutCredit::sole())->kind->toBe('hors_application')->source_id->toBeNull()->amount_xaf->toBe(1500);
});

it('le même gain envoyé depuis deux onglets ne compte qu’une fois', function () {
    [$premier, $second] = [($this->ongletDuGain)('200', 'Relevé refait'), ($this->ongletDuGain)('200', 'Relevé refait')];
    ($this->ajouter)($premier)->assertSeeText("200\u{A0}FCFA ajoutés");
    ($this->ajouter)($second)->assertSeeText("Le reste a changé pendant ta lecture : il est de 200\u{A0}FCFA.")->assertSee('value="Relevé refait"', false);
    expect(RelayPayoutCredit::sole()->amount_xaf)->toBe(200);
});

it('un gain identique retapé se confirme ; un autre gain passe tout de suite', function () {
    ($this->ajouter)(($this->ongletDuGain)('200', 'Relevé refait'));
    // Après un retour du navigateur, la page est fraîche : seul le gain déjà noté peut prévenir.
    $encore = ($this->ongletDuGain)('200', 'relevé refait ');
    ($this->ajouter)($encore)->assertSeeText('Tu as déjà noté ce gain')->assertSee('name="autre_gain"', false);
    $this->assertDatabaseCount('relay_payout_credits', 1);

    ($this->ajouter)(['autre_gain' => '1'] + $encore)->assertSeeText('ajoutés');
    ($this->ajouter)(($this->ongletDuGain)('200', 'Trois contacts'))->assertSeeText('ajoutés')->assertDontSee('name="autre_gain"', false);
    expect($this->paie->solde($this->lou->id)['gagne'])->toBe(600);
});

it('une fois soldé, mène au prochain relais à payer', function () {
    foreach (['Bob' => 500, 'Cléo' => 2500] as $nom => $montant) {
        $autre = User::factory()->create(['name' => $nom]);
        $this->paie->ajouterGain($this->agent, ['relay_id' => $autre->id, 'amount_xaf' => $montant, 'earned_on' => '2026-12-20', 'reason' => 'Travail fictif']);
    }
    $this->get($this->page)->assertSeeText('Il en reste 2 à payer')->assertSee(route('admin.relais.voir', $autre));
});

it('gagné moins versé égale toujours le reste, annulations comprises', function (int $graine) {
    mt_srand($graine);
    $bilans = app(BilanDesRelais::class);
    [$gains, $versements, $refus] = [[], [], 0];
    $attendu = function () use (&$gains, &$versements): int {
        return array_sum($gains) - array_sum($versements);
    };
    foreach (range(1, 60) as $_) {
        $geste = mt_rand(1, 10);
        try {
            if ($geste <= 4) {
                $montant = 500 * mt_rand(1, 5);
                $gains[($this->gagner)($montant)->id] = $montant;
            } elseif ($geste <= 7) {
                $montant = 500 * mt_rand(1, 8);
                $permis = $montant <= $attendu();
                $versements[$this->paie->enregistrerVersement($this->agent, ($this->champs)((string) $montant))->id] = $montant;
                expect($permis)->toBeTrue();
            } elseif ($geste === 8 && $versements !== []) {
                $this->paie->annulerVersement($this->agent, $cle = array_rand($versements), 'Erreur');
                unset($versements[$cle]);
            } elseif ($gains !== []) {
                $cle = array_rand($gains);
                $permis = $gains[$cle] <= $attendu();
                $this->paie->annulerGain($this->agent, $cle, 'Erreur');
                expect($permis)->toBeTrue();
                unset($gains[$cle]);
            }
        } catch (ValidationException) {
            // Un refus ne change rien : ni avance, ni annulation d'un gain déjà versé.
            expect($permis)->toBeFalse();
            $refus++;
        }
        $lu = $bilans->pour($this->lou->id);
        expect([$lu->gagne, $lu->verse, $lu->reste])->toBe([array_sum($gains), array_sum($versements), $attendu()])
            ->and($lu->reste)->toBeGreaterThanOrEqual(0)
            ->and($this->paie->solde($this->lou->id)['solde'])->toBe($lu->reste);
    }
    expect($refus)->toBeGreaterThan(0)
        ->and(RelayPayoutCredit::query()->whereNotNull('cancelled_at')->count())->toBeGreaterThan(0)
        ->and(RelayPayoutTransfer::query()->whereNotNull('cancelled_at')->count())->toBeGreaterThan(0);
})->with([7, 26, 500]);
