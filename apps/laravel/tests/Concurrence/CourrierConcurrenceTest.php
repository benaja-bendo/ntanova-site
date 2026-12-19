<?php

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use Illuminate\Support\Facades\DB;

/**
 * Les courriers en file, lus par une connexion qui n'est pas celle du test : une transaction annulée
 * sur la connexion du test ne peut pas faire disparaître un courrier déjà mis en file.
 */
function courriersEnFile(): int
{
    return (int) DB::connection('pgsql_file')->table('jobs')->count();
}

beforeEach(function () {
    config([
        'database.connections.pgsql_file' => config('database.connections.pgsql'),
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'pgsql_file',
    ]);
});

it('ne met aucun courrier en file quand la création de l\'invitation échoue', function () {
    $invitant = compteAdministrateur();
    $site = Campus::factory()->retiree()->create();

    expect(fn () => app(InviterDansUneEcole::class)->handle($invitant, 'directrice@exemple.test', RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.'))
        ->toThrow(InvitationImpossible::class);

    expect(courriersEnFile())->toBe(0)
        ->and(SchoolInvitation::query()->count())->toBe(0);
});

it('ne met aucun courrier en file quand la transaction qui entoure la création est annulée', function () {
    $invitant = compteAdministrateur();
    $site = Campus::factory()->publiee()->create();

    DB::beginTransaction();
    $invitation = app(InviterDansUneEcole::class)->handle($invitant, 'directrice@exemple.test', RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');

    expect(SchoolInvitation::query()->whereKey($invitation->id)->exists())->toBeTrue()
        ->and(courriersEnFile())->toBe(0, 'Le courrier ne doit pas partir avant la validation.');

    DB::rollBack();

    expect(SchoolInvitation::query()->count())->toBe(0)
        ->and(courriersEnFile())->toBe(0, 'Une invitation annulée ne laisse aucun courrier.');
});

it('met le courrier en file seulement après la validation de la transaction qui entoure la création', function () {
    $invitant = compteAdministrateur();
    $site = Campus::factory()->publiee()->create();

    DB::beginTransaction();
    app(InviterDansUneEcole::class)->handle($invitant, 'directrice@exemple.test', RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');

    expect(courriersEnFile())->toBe(0);

    DB::commit();

    expect(courriersEnFile())->toBe(1);
});

it('n\'envoie qu\'un courrier quand deux processus créent la même invitation en même temps', function () {
    $invitant = compteAdministrateur();
    $site = Campus::factory()->publiee()->create();
    $arguments = ['invitant' => $invitant->id, 'email' => 'directrice@exemple.test', 'institution' => $site->institution_id, 'site' => $site->id];

    $resultats = $this->jouerEnSimultane([['inviter', $arguments], ['inviter', $arguments]]);

    $this->verifierRefusPropres($resultats);
    expect(count(array_filter(array_column($resultats, 'ok'))))->toBe(1)
        ->and(SchoolInvitation::query()->count())->toBe(1)
        ->and(courriersEnFile())->toBe(1);

    $refus = collect($resultats)->firstWhere('ok', false);
    expect($refus['classe'])->toBe(InvitationImpossible::class)
        ->and($refus['sqlstate'])->toBeNull();
});
