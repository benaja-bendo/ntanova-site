<?php

use App\Actions\Relais\GererPaieRelais;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * Un mandat actif de gestionnaire sur un site, et l'administrateur qui agit.
 *
 * @return array{mandat: SchoolMembership, auteur: User, site: Campus}
 */
function mandatEtAuteur(string $statut = 'actif'): array
{
    $site = Campus::factory()->publiee()->create();
    $mandat = SchoolMembership::factory()->gestionnaire($site)->create();

    if ($statut === 'suspendu') {
        $mandat->update(['status' => StatutMandat::Suspendu]);
    }

    return ['mandat' => $mandat, 'auteur' => compteAdministrateur(), 'site' => $site];
}

it('ne journalise qu\'une suspension quand deux processus suspendent le même mandat', function () {
    ['mandat' => $mandat, 'auteur' => $auteur] = mandatEtAuteur();

    $resultats = $this->jouerEnSimultane([
        ['suspendre', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['suspendre', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
    ]);

    expect(array_column($resultats, 'ok'))->toBe([true, true])
        ->and($mandat->fresh()->status)->toBe(StatutMandat::Suspendu);
    expect($this->verifierChaineDuJournal('mandats', $mandat->id, 'suspendu', 'actif'))->toBe(['suspendu']);
});

it('finit sur un seul état quand un mandat est suspendu et retiré en même temps', function () {
    ['mandat' => $mandat, 'auteur' => $auteur] = mandatEtAuteur();

    $resultats = $this->jouerEnSimultane([
        ['suspendre', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    expect($resultats[1]['ok'])->toBeTrue('Le retrait réussit toujours : il accepte l\'état actif comme l\'état suspendu.');

    $mandat->refresh();
    expect($mandat->status)->toBe(StatutMandat::Retire)
        ->and($mandat->revoked_at)->not->toBeNull();

    $gestes = $this->verifierChaineDuJournal('mandats', $mandat->id, 'retire', 'actif');
    expect($gestes)->toBeIn([['retire'], ['suspendu', 'retire']], 'Jamais une suspension écrite après le retrait.');
});

it('finit sur un seul état quand un mandat suspendu est retiré et rétabli en même temps', function () {
    ['mandat' => $mandat, 'auteur' => $auteur] = mandatEtAuteur('suspendu');

    $resultats = $this->jouerEnSimultane([
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['retablir', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    expect($resultats[0]['ok'])->toBeTrue();

    expect($mandat->fresh()->status)->toBe(StatutMandat::Retire);

    $gestes = $this->verifierChaineDuJournal('mandats', $mandat->id, 'retire', 'suspendu');
    expect($gestes)->toBeIn([['retire'], ['retabli', 'retire']], 'Jamais un rétablissement écrit après le retrait.');
});

it('ne retire qu\'une fois un mandat que deux processus retirent ensemble', function () {
    ['mandat' => $mandat, 'auteur' => $auteur] = mandatEtAuteur();

    $resultats = $this->jouerEnSimultane([
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
    ]);

    expect(array_column($resultats, 'ok'))->toBe([true, true, true]);
    expect($this->verifierChaineDuJournal('mandats', $mandat->id, 'retire', 'actif'))->toBe(['retire']);
});

it('n\'ouvre qu\'un mandat et qu\'une entrée de journal quand deux processus accordent le même mandat', function () {
    $site = Campus::factory()->publiee()->create();
    $beneficiaire = User::factory()->create();
    $arguments = ['compte' => $beneficiaire->id, 'role' => RoleEcole::GestionnaireDePage->value, 'institution' => $site->institution_id, 'site' => $site->id];

    $resultats = $this->jouerEnSimultane([['accorder', $arguments], ['accorder', $arguments], ['accorder', $arguments]]);

    expect(array_column($resultats, 'ok'))->toBe([true, true, true], json_encode($resultats))
        ->and(SchoolMembership::query()->where('user_id', $beneficiaire->id)->count())->toBe(1)
        ->and(array_unique(array_column(array_column($resultats, 'valeur'), 'mandat')))->toHaveCount(1);

    expect(Activity::query()->where('log_name', 'mandats')->where('event', 'accorde')->count())->toBe(1);
});

it('refuse proprement le second octroi quand le mandat vient d\'être suspendu', function () {
    ['mandat' => $mandat, 'auteur' => $auteur, 'site' => $site] = mandatEtAuteur();

    $resultats = $this->jouerEnSimultane([
        ['suspendre', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['accorder', ['compte' => $mandat->user_id, 'role' => RoleEcole::GestionnaireDePage->value, 'institution' => $site->institution_id, 'site' => $site->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    expect(SchoolMembership::query()->where('user_id', $mandat->user_id)->open()->count())->toBeLessThanOrEqual(1)
        ->and(SchoolMembership::query()->where('user_id', $mandat->user_id)->count())->toBe(1);
    $this->verifierChaineDuJournal('mandats', $mandat->id, $mandat->fresh()->status->value, 'actif');
});

it('n\'ouvre jamais deux mandats quand un octroi croise le retrait du mandat existant', function () {
    ['mandat' => $mandat, 'auteur' => $auteur, 'site' => $site] = mandatEtAuteur();

    $resultats = $this->jouerEnSimultane([
        ['retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id]],
        ['accorder', ['compte' => $mandat->user_id, 'role' => RoleEcole::GestionnaireDePage->value, 'institution' => $site->institution_id, 'site' => $site->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    $ouverts = SchoolMembership::query()->where('user_id', $mandat->user_id)->whereIn('status', ['actif', 'suspendu'])->count();

    expect($mandat->fresh()->status)->toBe(StatutMandat::Retire)
        ->and($ouverts)->toBeLessThanOrEqual(1);
});

it('fait attendre un retrait tant qu\'une autre transaction tient le verrou du mandat', function () {
    ['mandat' => $mandat, 'auteur' => $auteur] = mandatEtAuteur();

    DB::beginTransaction();
    SchoolMembership::query()->lockForUpdate()->findOrFail($mandat->id);

    $acteur = $this->lancerActeur('retirer', ['mandat' => $mandat->id, 'auteur' => $auteur->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() === 1, 'le retrait attend le verrou du mandat');

    expect($acteur->running())->toBeTrue('Le retrait doit attendre, pas passer outre le verrou.')
        ->and(SchoolMembership::query()->find($mandat->id)->status)->toBe(StatutMandat::Actif);

    DB::commit();

    expect($this->resultat($acteur)['ok'])->toBeTrue()
        ->and($mandat->fresh()->status)->toBe(StatutMandat::Retire);
});

it('fait attendre un octroi tant qu\'une autre transaction tient le verrou du compte', function () {
    $site = Campus::factory()->publiee()->create();
    $beneficiaire = User::factory()->create();

    DB::beginTransaction();
    User::query()->lockForUpdate()->findOrFail($beneficiaire->id);

    $acteur = $this->lancerActeur('accorder', ['compte' => $beneficiaire->id, 'role' => RoleEcole::GestionnaireDePage->value, 'institution' => $site->institution_id, 'site' => $site->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() === 1, 'l\'octroi attend le verrou du compte');

    expect(SchoolMembership::query()->where('user_id', $beneficiaire->id)->exists())->toBeFalse();

    DB::commit();

    expect($this->resultat($acteur)['ok'])->toBeTrue()
        ->and(SchoolMembership::query()->where('user_id', $beneficiaire->id)->count())->toBe(1);
});

it('ne conserve qu’une proposition sur une version malgré deux envois simultanés', function (bool $rejeu) {
    ['mandat' => $mandat, 'site' => $site] = mandatEtAuteur();
    $autre = SchoolMembership::factory()->gestionnaire($site)->create();
    $envoi = fn ($droit) => ['horaires', [
        'site' => $site->id, 'mandat' => $droit->id, 'auteur' => $droit->user_id, 'envoi' => (string) Str::uuid(),
    ]];
    $premier = $envoi($mandat);
    $resultats = $this->jouerEnSimultane([$premier, $rejeu ? $premier : $envoi($autre)]);

    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount($rejeu ? 2 : 1);
    if (! $rejeu) {
        expect(array_column($resultats, 'classe'))->toBe([ValidationException::class])
            ->and(implode(' ', array_column($resultats, 'message')))->toContain('Des horaires attendent déjà une décision.');
    }
    $this->assertDatabaseCount('page_proposals', 1);
    expect(Activity::where('log_name', 'page')->count())->toBe(1);
})->with([true, false]);

test('deux dossiers identiques décidés simultanément ne créent qu’un site et aucune école orpheline', function () {
    $id = compteAdministrateur()->id;
    $envoi = fn () => ['creer-site', ['auteur' => $id, 'item' => SchoolReport::factory()->create()->id]];
    $resultats = $this->jouerEnSimultane([$envoi(), $envoi()]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)
        ->and(array_column($resultats, 'classe'))->toBe([ValidationException::class]);
    $this->assertDatabaseCount('institutions', 1);
    $this->assertDatabaseCount('campuses', 1);
    $this->assertDatabaseCount('school_memberships', 0);
});

test('un relevé accepté deux fois en même temps ne se compte qu’une fois au relais', function () {
    $releve = SchoolReport::factory()->create(['origin' => 'relais']);
    $envoi = ['creer-site', ['auteur' => compteAdministrateur()->id, 'item' => $releve->id, 'champs' => ['crediter_relais' => '1', 'montant_relais' => 500]]];
    expect(array_filter(array_column($this->jouerEnSimultane([$envoi, $envoi]), 'ok')))->toHaveCount(1);
    $this->assertDatabaseCount('relay_payout_credits', 1);
    $this->assertDatabaseCount('campuses', 1);
});

test('un versement confirmé deux fois en même temps ne se note qu’une fois, et deux versements ne dépassent pas le reste', function () {
    $agent = compteAdministrateur();
    $relais = User::factory()->create();
    $jour = now('Africa/Brazzaville')->toDateString();
    app(GererPaieRelais::class)->ajouterGain($agent, ['relay_id' => $relais->id, 'amount_xaf' => 3500, 'earned_on' => $jour, 'reason' => 'Travail fictif']);
    $envoi = fn () => ['verser', ['auteur' => $agent->id, 'champs' => ['relay_id' => $relais->id, 'amount_xaf' => 1000, 'paid_on' => $jour, 'envoi' => (string) Str::uuid7()]]];
    $double = $envoi();
    $resultats = $this->jouerEnSimultane([$double, $double]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(2);
    $this->assertDatabaseCount('relay_payout_transfers', 1);

    // Reste 2 500 : trois versements de 1 000 à la fois, deux passent.
    $resultats = $this->jouerEnSimultane([$envoi(), $envoi(), $envoi()]);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(2)
        ->and(app(GererPaieRelais::class)->solde($relais->id)['solde'])->toBe(500);
});
