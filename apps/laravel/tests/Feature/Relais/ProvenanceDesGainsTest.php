<?php

use App\Actions\Relais\BilanDesRelais;
use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\RelayPayoutCredit;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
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
    $this->migration = fn (): object => require database_path('migrations/2026_12_27_100000_keep_the_origin_of_relay_payout_credits.php');
    // Un relevé de l'ancien site, tel que la reprise le garde.
    $this->ancien = function (array $champs = []): string {
        DB::table('field_submissions')->insert($champs + [
            'id' => $id = (string) Str::uuid(), 'relay_id' => $this->lou->id, 'campus_id' => Campus::factory()->create()->id, 'status' => 'accepte', 'origin' => 'import',
            'sign_name' => 'Enseigne fictive', 'taken_at' => '2026-11-18 10:00:00+00', 'received_at' => '2026-11-18 11:00:00+00', 'payload' => '{}',
        ]);

        return $id;
    };
    // Le gain que l'ancien site en avait calculé. 23 h 30 à Londres est déjà le lendemain à Brazzaville.
    $this->repris = fn (string $releve, array $champs = []): array => $champs + [
        'id' => (string) Str::uuid(), 'relay_id' => $this->lou->id, 'kind' => 'releve', 'source_id' => $releve, 'amount_xaf' => 500, 'earned_on' => '2026-11-19',
        'reason' => 'Calcul repris', 'origin' => 'supabase_submission', 'source_earned_at' => '2026-11-18 23:30:01.654321+00', 'source_reviewed_by' => null, 'recorded_by' => null,
        'created_at' => '2026-11-18 23:30:01', 'updated_at' => '2026-11-18 23:30:01',
    ];
    $this->gains = fn () => DB::table('relay_payout_credits');
});

it('garde les gains déjà notés, leurs auteurs et leurs annulations, à l’aller comme au retour', function () {
    $noter = fn (string $travail): RelayPayoutCredit => $this->paie->ajouterGain($this->agent, ['relay_id' => $this->lou->id, 'amount_xaf' => 700, 'earned_on' => '2026-12-20', 'reason' => $travail]);
    $noter('Gardé');
    $this->paie->annulerGain($this->agent, $noter('Annulé')->id, 'Doublon');
    $lire = fn (): array => ($this->gains)()->orderBy('id')->get(['id', 'relay_id', 'kind', 'source_id', 'amount_xaf', 'earned_on', 'reason', 'recorded_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_at', 'updated_at'])->all();
    $avant = $lire();

    ($this->migration)()->down();
    expect(DB::getSchemaBuilder()->hasColumn('relay_payout_credits', 'origin'))->toBeFalse()->and($lire())->toEqual($avant);
    refuseParLaBase(fn () => ($this->gains)()->update(['recorded_by' => null]));

    ($this->migration)()->up();
    expect($lire())->toEqual($avant)->and(($this->gains)()->pluck('origin')->all())->toBe(['laravel', 'laravel']);
});

it('refuse de revenir en arrière dès qu’une provenance serait perdue, même sur un gain annulé', function (Closure $gain) {
    ($this->gains)()->insert($gain->call($this));
    $avant = ($this->gains)()->get()->all();
    expect(fn () => ($this->migration)()->down())->toThrow(LogicException::class, 'provenance');
    expect(($this->gains)()->get()->all())->toEqual($avant);
})->with([
    'calcul automatique' => [fn () => ($this->repris)(($this->ancien)())],
    'calcul automatique annulé' => [fn () => ($this->repris)(($this->ancien)(), ['cancelled_at' => now(), 'cancelled_by' => $this->agent->id, 'cancel_reason' => 'Doublon'])],
    'noté à la main sur l’ancien site' => [fn () => ($this->repris)('', ['kind' => 'hors_application', 'source_id' => null, 'origin' => 'supabase_manual', 'source_earned_at' => null, 'recorded_by' => $this->agent->id])],
]);

it('la base n’admet un gain sans auteur que relié à un relevé repris, accepté, du même relais', function () {
    $releve = ($this->ancien)();
    $autre = User::factory()->create();
    $manuel = ['kind' => 'hors_application', 'source_id' => null, 'source_earned_at' => null];
    $refuses = [
        'relevé inconnu' => ($this->repris)((string) Str::uuid()),
        'relevé en attente' => ($this->repris)(($this->ancien)(['status' => 'a_valider'])),
        'relevé refusé' => ($this->repris)(($this->ancien)(['status' => 'refuse'])),
        'relevé d’une autre origine' => ($this->repris)(($this->ancien)(['origin' => 'terrain'])),
        'autre relais' => ($this->repris)($releve, ['relay_id' => $autre->id]),
        'sans relevé' => ($this->repris)($releve, ['source_id' => null]),
        'sans instant' => ($this->repris)($releve, ['source_earned_at' => null]),
        'instant infini' => ($this->repris)($releve, ['source_earned_at' => 'infinity']),
        'jour lu à Londres' => ($this->repris)($releve, ['earned_on' => '2026-11-18']),
        'auteur inventé' => ($this->repris)($releve, ['recorded_by' => $this->agent->id]),
        'relecteur inconnu des comptes' => ($this->repris)($releve, ['source_reviewed_by' => (string) Str::uuid()]),
        'autre genre' => ($this->repris)($releve, ['kind' => 'mission']),
        'origine inconnue' => ($this->repris)($releve, ['origin' => 'autre']),
        'gain d’ici sans auteur' => ($this->repris)('', $manuel + ['origin' => 'laravel']),
        'gain d’ici avec un relecteur de l’ancien site' => ($this->repris)('', $manuel + ['origin' => 'laravel', 'recorded_by' => $this->agent->id, 'source_reviewed_by' => $this->agent->id]),
        'gain d’ici avec un instant de l’ancien site' => ($this->repris)('', ['source_earned_at' => now()] + $manuel + ['origin' => 'laravel', 'recorded_by' => $this->agent->id]),
        'gain manuel ancien sans auteur' => ($this->repris)('', $manuel + ['origin' => 'supabase_manual']),
        'gain manuel ancien relié à un relevé' => ($this->repris)($releve, ['source_id' => $releve] + $manuel + ['origin' => 'supabase_manual', 'recorded_by' => $this->agent->id]),
    ];
    foreach ($refuses as $cas => $gain) {
        refuseParLaBase(fn () => ($this->gains)()->insert($gain));
        expect(($this->gains)()->count())->toBe(0, $cas);
    }

    ($this->gains)()->insert($gain = ($this->repris)($releve));
    ($this->gains)()->insert(($this->repris)(($this->ancien)(), ['source_reviewed_by' => $this->agent->id]));
    ($this->gains)()->insert(($this->repris)('', $manuel + ['origin' => 'supabase_manual', 'recorded_by' => $this->agent->id]));
    // L'instant de la source reste entier, et la preuve ne se retire plus sous le gain.
    expect(DB::scalar("select source_earned_at = '2026-11-18 23:30:01.654321+00'::timestamptz from relay_payout_credits where id = ?", [$gain['id']]))->toBeTrue();
    foreach ([['status' => 'refuse'], ['relay_id' => $autre->id], ['origin' => 'terrain']] as $change) {
        refuseParLaBase(fn () => DB::table('field_submissions')->where('id', $releve)->update($change));
    }
    refuseParLaBase(fn () => DB::table('field_submissions')->where('id', $releve)->delete());
    // Le reste du relevé n'est pas figé : l'école peut changer de fiche.
    DB::table('field_submissions')->where('id', $releve)->update(['campus_id' => Campus::factory()->create()->id]);
});

it('compte le gain repris, dit d’où il vient, et ne le compte jamais deux fois', function () {
    $releve = ($this->ancien)();
    ($this->gains)()->insert($inconnu = ($this->repris)($releve));
    $relu = User::factory()->create(['name' => 'Ada Relectrice']);
    ($this->gains)()->insert(($this->repris)(($this->ancien)(), ['source_reviewed_by' => $relu->id]));
    ($this->gains)()->insert(($this->repris)('', ['kind' => 'hors_application', 'source_id' => null, 'origin' => 'supabase_manual', 'source_earned_at' => null, 'recorded_by' => $this->agent->id, 'reason' => 'Trois contacts']));
    $this->paie->ajouterGain($this->agent, ['relay_id' => $this->lou->id, 'amount_xaf' => 250, 'earned_on' => '2026-12-20', 'reason' => 'Travail d’ici']);
    $textes = fn (): array => collect(iterator_to_array(HTMLDocument::createFromString($this->get($this->page)->assertOk()->getContent(), LIBXML_NOERROR)->querySelectorAll('.ecritures > li > .indication')))
        ->map(fn ($noeud): string => Str::squish($noeud->textContent))->all();

    expect($this->paie->solde($this->lou->id))->toBe(['gagne' => 1750, 'verse' => 0, 'solde' => 1750])
        ->and($textes())->toEqualCanonicalizing([
            'Calcul automatique avant migration · relecteur inconnu',
            'Calcul automatique avant migration · relevé relu par Ada Relectrice le 19 novembre 2026',
            'Trois contacts · noté à la main avant migration',
            'Travail d’ici',
        ]);

    // L'annulation, elle, a toujours un auteur. Le relevé annulé ne se recompte ni par la base ni par le produit.
    $recompter = fn () => $this->paie->ajouterGain($this->agent, ['relay_id' => $this->lou->id, 'kind' => 'releve', 'source_id' => $releve, 'amount_xaf' => 500, 'earned_on' => '2026-12-20', 'reason' => 'Encore']);
    refuseParLaBase(fn () => ($this->gains)()->insert(($this->repris)($releve)));
    expect($recompter)->toThrow(ValidationException::class);
    $this->post(route('admin.paie.gains.annuler', $inconnu['id']), ['motif' => 'Doublon'])->assertRedirect($this->page);
    $this->assertDatabaseHas('relay_payout_credits', ['id' => $inconnu['id'], 'origin' => 'supabase_submission', 'recorded_by' => null, 'cancelled_by' => $this->agent->id, 'cancel_reason' => 'Doublon']);
    refuseParLaBase(fn () => ($this->gains)()->insert(($this->repris)($releve)));
    expect($recompter)->toThrow(ValidationException::class)
        ->and(app(BilanDesRelais::class)->pour($this->lou->id)->getAttribute('reste'))->toBe(1250)
        ->and($textes())->toContain('Calcul automatique avant migration · relecteur inconnu');
});

it('aucun formulaire ne pose une origine, un relecteur ou un instant de l’ancien site', function () {
    $faux = ['origin' => 'supabase_submission', 'source_reviewed_by' => $this->agent->id, 'source_earned_at' => '2026-11-18 23:30:01+00', 'recorded_by' => $this->lou->id, 'kind' => 'releve', 'source_id' => ($this->ancien)()];
    $this->post(route('admin.paie.gains.ajouter'), $faux + ['relay_id' => $this->lou->id, 'amount_xaf' => '500', 'earned_on' => '2026-11-19', 'reason' => 'Travail'])->assertSessionHasNoErrors();
    $attendu = ['origin' => 'laravel', 'source_reviewed_by' => null, 'source_earned_at' => null, 'recorded_by' => $this->agent->id];
    $this->assertDatabaseHas('relay_payout_credits', $attendu + ['kind' => 'hors_application', 'source_id' => null]);

    // L'appel direct du geste ne le permet pas davantage.
    $this->paie->ajouterGain($this->agent, ['kind' => 'hors_application', 'source_id' => null, 'reason' => 'Appel direct'] + $faux + ['relay_id' => $this->lou->id, 'amount_xaf' => 300, 'earned_on' => '2026-11-19']);
    $this->assertDatabaseHas('relay_payout_credits', $attendu + ['reason' => 'Appel direct']);
    expect(($this->gains)()->where('origin', '<>', 'laravel')->count())->toBe(0);
});
