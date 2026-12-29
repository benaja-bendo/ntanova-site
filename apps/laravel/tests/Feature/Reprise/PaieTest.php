<?php

use App\Actions\Relais\GererPaieRelais;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

/** @return array{Connection,string,string,string} */
function paieFictive(bool $contrat = true): array
{
    if (! $contrat && DB::connection()->getSchemaBuilder()->hasColumn('relay_payout_credits', 'origin')) {
        (require database_path('migrations/2026_12_27_100000_keep_the_origin_of_relay_payout_credits.php'))->down();
    }
    $source = Source::preparer();
    $admin = Source::compte($source);
    Source::administrateur($source, $admin);
    $a = Source::compte($source);
    Source::relais($source, $a);
    $site = Source::site($source, Source::etablissement($source), ['publication' => 'prete']);
    $id = (string) Str::uuid();
    $date = '2026-11-18 23:30:01+00';
    $source->table('field_submissions')->insert(['id' => $id, 'relay_id' => $a, 'status' => 'accepte', 'campus_id' => $site,
        'taken_at' => '2026-11-18 10:00:00+00', 'sign_name' => 'Enseigne fictive', 'decided_at' => $date]);
    $source->table('submission_reviews')->insert(['submission_id' => $id, 'reviewed_at' => $date, 'reviewed_by' => $admin, 'changes' => '{"sign_name":"Enseigne relue"}']);
    $source->table('payout_transfers')->insert(['relay_id' => $a, 'recorded_by' => $admin, 'amount_xaf' => 200, 'paid_on' => '2026-11-20']);

    return [$source, $a, $admin, $id];
}

test('la paie suit les fonctions historiques par relais même à solde nul, avec les deux annulations', function () {
    [$source, $a, $admin, $id] = paieFictive();
    $b = Source::compte($source);
    Source::relais($source, $b);
    $base = ['relay_id' => $b, 'recorded_by' => $admin, 'amount_xaf' => 1200];
    $annulation = ['cancelled_by' => $admin, 'cancelled_at' => now(), 'cancel_reason' => 'Erreur fictive'];
    foreach ([[], $annulation] as $cas) {
        $source->table('payout_credits')->insert($base + $cas + ['reason' => 'Travail fictif', 'earned_on' => '2026-11-19']);
        $source->table('payout_transfers')->insert($base + $cas + ['paid_on' => '2026-11-20', 'reference' => 'Référence privée']);
    }

    [$code, $sortie] = lancerLaReprise();
    expect($code)->toBe(0);
    expect($sortie)->toContain('gains | 3 | 3', 'versements | 3 | 3')->not->toContain('Référence privée', 'Erreur fictive');
    $this->assertDatabaseCount('relay_payout_credits', 0);
    $this->assertDatabaseCount('relay_payout_transfers', 0);

    foreach ([false, true] as $rejeu) {
        expect(lancerLaReprise(['--ecrire' => true, '--reprendre' => $rejeu])[0])->toBe(0);
        $this->assertDatabaseCount('relay_payout_credits', 3);
        $this->assertDatabaseCount('relay_payout_transfers', 3);
        $this->assertDatabaseHas('relay_payout_credits', ['source_id' => $id, 'earned_on' => '2026-11-19', 'origin' => 'supabase_submission', 'recorded_by' => null, 'source_reviewed_by' => $admin, 'amount_xaf' => 500]);
        foreach (['relay_payout_credits', 'relay_payout_transfers'] as $table) {
            $this->assertDatabaseHas($table, ['relay_id' => $b, 'cancelled_by' => $admin, 'cancel_reason' => 'Erreur fictive']);
        }
        expect(app(GererPaieRelais::class)->solde($a))->toBe(['gagne' => 500, 'verse' => 200, 'solde' => 300]);
        expect(app(GererPaieRelais::class)->solde($b))->toBe(['gagne' => 1200, 'verse' => 1200, 'solde' => 0]);
        $this->assertDatabaseCount('relay_missions', 0);
    }
});

test('la reprise refuse une paie non justifiable sans inventer de signataire ou de montant', function (string $cas, string $motif) {
    [$source, $a, $admin, $id] = paieFictive();
    match ($cas) {
        'semaine' => $source->table('payout_statements')->insert(['relay_id' => $a, 'total_xaf' => 200, 'paid_at' => now()]),
        'mission' => $source->table('missions')->insert(['relay_id' => $a, 'closed_by_submission_id' => $id, 'status' => 'done', 'pay_xaf' => 900]),
        'prime', 'essai' => $source->table('payout_lines')->insert(['relay_id' => $a, 'submission_id' => $id, 'amount_xaf' => 100, 'kind' => $cas === 'prime' ? 'contact' : 'trial_bundle']),
        'auteur nul' => $source->table('submission_reviews')->update(['reviewed_by' => null]),
        'microseconde' => $source->table('submission_reviews')->update(['reviewed_at' => '2026-11-18 23:30:01.000001+00']),
        'gain manuel' => $source->table('payout_credits')->insert(['relay_id' => $a, 'amount_xaf' => 500, 'reason' => 'Essai', 'earned_on' => '2026-11-20']),
        'doublon' => $source->table('payout_lines')->insert(array_fill(0, 2, ['relay_id' => $a, 'submission_id' => $id, 'amount_xaf' => 500, 'kind' => 'submission'])),
        'non daté' => $source->table('field_submissions')->update(['decided_at' => null]),
        'autre date' => $source->table('submission_reviews')->update(['reviewed_at' => now()]),
        'tiers' => $source->table('submission_reviews')->update(['reviewed_by' => $a]),
        'anonyme' => $source->table('payout_transfers')->update(['recorded_by' => null]),
        'annulation' => $source->table('payout_transfers')->update(['cancelled_at' => now(), 'cancel_reason' => 'Auteur absent']),
        'avance' => $source->table('payout_transfers')->update(['amount_xaf' => 700]),
        'refus' => $source->table('field_submissions')->update(['direction_seen' => 'refus']),
    };
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain($motif);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('relay_payout_credits', 0);
    $this->assertDatabaseCount('relay_payout_transfers', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
})->with([
    ['semaine', 'Semaine'], ['mission', 'Mission'], ['prime', 'Prime'], ['essai', 'Forfait'],
    ['auteur nul', 'Auteur'], ['microseconde', 'Auteur'], ['gain manuel', 'Auteur'], ['doublon', 'double'], ['non daté', 'sans date'], ['autre date', 'Auteur'], ['tiers', 'Auteur'], ['anonyme', 'Auteur'],
    ['annulation', 'Auteur'], ['avance', 'Solde'], ['refus', 'Refus'],
]);

test('un rejeu ne supprime ni une nouvelle écriture ni une annulation, et refuse un autre instantané', function (string $cas) {
    [$source, $a, $admin] = paieFictive();
    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    $versements = DB::table('relay_payout_transfers');
    match ($cas) {
        'versement' => $versements->insert(['id' => Str::uuid(), 'relay_id' => $a, 'recorded_by' => $admin, 'amount_xaf' => 100, 'paid_on' => '2026-11-22']),
        'annulation' => $versements->update(['cancelled_by' => $admin, 'cancelled_at' => now(), 'cancel_reason' => 'À conserver']),
        'source' => $source->table('payout_transfers')->update(['note' => 'Modification sans changer le solde']),
        'retrait' => DB::table('campuses')->update(['publication' => 'retiree', 'retired_at' => now()]),
    };
    $avant = $versements->orderBy('id')->get()->all();
    $site = DB::table('campuses')->sole();
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain($cas === 'source' ? 'source a changé' : 'Écart');
    expect($versements->orderBy('id')->get()->all())->toEqual($avant);
    expect(DB::table('campuses')->sole())->toEqual($site);
    $this->assertDatabaseCount('activity_log', 1);
})->with(['versement', 'annulation', 'source', 'retrait']);

test('une décision de publication suffit à interdire le rejeu même si la fiche semble identique', function () {
    [, , $admin] = paieFictive();
    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    DB::table('publication_decisions')->insert([
        'campus_id' => DB::table('campuses')->sole()->id, 'actor_id' => $admin, 'action' => 'retrait',
        'reason' => 'Retrait fictif', 'version' => 3, 'created_at' => now(),
    ]);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('publication_decisions');
    $this->assertDatabaseCount('publication_decisions', 1);
    $this->assertDatabaseCount('activity_log', 1);
});

test('la source et la cible doivent concorder par relais même si le total général est identique', function () {
    [$source, $a, $admin] = paieFictive();
    $b = Source::compte($source);
    Source::relais($source, $b);
    $source->table('payout_credits')->insert(['relay_id' => $b, 'recorded_by' => $admin, 'amount_xaf' => 500, 'reason' => 'Travail fictif', 'earned_on' => '2026-11-19']);
    // Une anomalie dans la fonction source attribue le même montant à l'autre personne.
    $source->unprepared("create or replace function prive.relay_received(p_relay uuid default null)
        returns table (relay_id uuid, paid_on date, amount_xaf integer, reference text, recorded_at timestamptz)
        language sql stable as $$
        select '$b'::uuid, t.paid_on, t.amount_xaf, t.reference, t.recorded_at from public.payout_transfers t
        $$");

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Écart par relais');
    $this->assertDatabaseCount('relay_payout_credits', 0);
    $this->assertDatabaseCount('relay_payout_transfers', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
});

test('un gain historique déjà clos conserve son montant source sans nouvelle tarification', function () {
    [$source, $a, , $id] = paieFictive();
    $source->table('payout_lines')->insert(['submission_id' => $id, 'relay_id' => $a, 'kind' => 'submission', 'amount_xaf' => 475]);

    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    $this->assertDatabaseCount('relay_payout_credits', 1);
    expect(app(GererPaieRelais::class)->solde($a))->toBe(['gagne' => 475, 'verse' => 200, 'solde' => 275]);
});

test('un gain historique sans révision est repris sans signature même sans administrateur dans la source', function () {
    [$source, $a, , $id] = paieFictive();
    $source->table('submission_reviews')->delete();
    $source->table('payout_transfers')->delete();
    $source->table('prive.admins')->delete();
    $source->table('field_submissions')->update(['decided_at' => '2026-11-18 23:30:01.654321+00']);
    [$code, $sortie] = lancerLaReprise();
    expect($code)->toBe(0);
    expect($sortie)->toMatch('/Gains automatiques sans relecteur connu +1/')->not->toContain($id, $a);
    $this->assertDatabaseCount('relay_payout_credits', 0);
    foreach ([false, true] as $rejeu) {
        expect(lancerLaReprise(['--ecrire' => true, '--reprendre' => $rejeu])[0])->toBe(0);
        $gain = DB::table('relay_payout_credits')->sole();
        expect($gain)->toMatchArray([
            'id' => $id, 'source_id' => $id, 'relay_id' => $a, 'recorded_by' => null, 'source_reviewed_by' => null,
            'origin' => 'supabase_submission', 'amount_xaf' => 500, 'earned_on' => '2026-11-19',
        ]);
        expect($gain->reason)->toContain('relecteur inconnu');
        expect(DB::scalar("select source_earned_at = '2026-11-18 23:30:01.654321+00'::timestamptz from relay_payout_credits"))->toBeTrue();
        expect(app(GererPaieRelais::class)->solde($a))->toBe(['gagne' => 500, 'verse' => 0, 'solde' => 500]);
        $this->assertDatabaseCount('relay_payout_transfers', 0);
        $this->assertDatabaseCount('school_reports', 0);
        expect(DB::table('activity_log')->whereNotNull('causer_id')->exists())->toBeFalse();
    }
});

test('la provenance ne peut pas être remplacée au rejeu même à soldes inchangés', function (string $cas) {
    [$source, , $admin, $id] = paieFictive();
    $source->table('submission_reviews')->delete();
    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    match ($cas) {
        'source' => $source->table('submission_reviews')->insert(['submission_id' => $id, 'reviewed_at' => '2026-11-18 23:30:01+00', 'reviewed_by' => $admin]),
        'cible' => DB::table('relay_payout_credits')->update(['source_reviewed_by' => $admin]),
        'instant' => DB::table('relay_payout_credits')->update(['source_earned_at' => '2026-11-18 23:30:01.000001+00']),
    };
    $avant = DB::table('relay_payout_credits')->sole();
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain($cas === 'source' ? 'source a changé' : 'Écart');
    expect(DB::table('relay_payout_credits')->sole())->toEqual($avant);
    $this->assertDatabaseCount('activity_log', 1);
})->with(['source', 'cible', 'instant']);

test('le contrat refuse une dérogation hors du gain automatique et protège la référence après annulation', function () {
    [$source, $a, $admin, $id] = paieFictive();
    $source->table('submission_reviews')->delete();
    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    $gains = DB::table('relay_payout_credits');
    $envoi = DB::table('field_submissions');
    foreach ([['recorded_by' => $admin], ['source_id' => null], ['source_earned_at' => null],
        ['relay_id' => $admin], ['kind' => 'hors_application'], ['earned_on' => '2026-11-18'], ['origin' => 'laravel'],
        ['origin' => 'supabase_manual', 'source_id' => null, 'source_earned_at' => null, 'kind' => 'hors_application']] as $changement) {
        refuseParLaBase(fn () => $gains->update($changement));
    }
    refuseParLaBase(fn () => $envoi->update(['status' => 'a_valider']));
    refuseParLaBase(fn () => $envoi->update(['origin' => 'autre']));
    refuseParLaBase(fn () => $envoi->delete());
    $natif = ['id' => Str::uuid(), 'relay_id' => $a, 'kind' => 'hors_application', 'amount_xaf' => 400, 'earned_on' => '2026-11-20', 'reason' => 'Essai'];
    refuseParLaBase(fn () => $gains->insert($natif));
    $gains->insert($natif + ['recorded_by' => $admin]);
    $this->assertDatabaseHas('relay_payout_credits', ['id' => $natif['id'], 'origin' => 'laravel', 'recorded_by' => $admin]);
    $original = (array) DB::table('relay_payout_credits')->where('id', $id)->sole();
    unset($original['required_status'], $original['required_origin']);
    $original['id'] = Str::uuid();
    DB::table('relay_payout_credits')->where('id', $id)->update(['cancelled_at' => now(), 'cancelled_by' => $admin, 'cancel_reason' => 'Essai']);
    refuseParLaBase(fn () => $gains->insert($original));
    $this->assertDatabaseCount('relay_payout_credits', 2);
});

test('le schéma initial ne reçoit jamais une fausse signature de secours', function () {
    [$source] = paieFictive(false);
    $source->table('submission_reviews')->delete();
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Schéma de provenance des gains absent');
    $this->assertDatabaseCount('import_snapshots', 0);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('relay_payout_credits', 0);
});

test('un refus historique sur un site déjà publié est compté sans bloquer la reprise', function () {
    [$source, $a, , $id] = paieFictive();
    $source->table('campuses')->update(['publication' => 'publiee', 'public_number' => 670099, 'slug' => 'historique']);
    $source->table('field_submissions')->where('id', $id)->update(['direction_seen' => 'refus']);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(0, $sortie);
    expect($sortie)->toMatch('/Alertes historiques sur sites déjà arbitrés +1/');
    $this->assertDatabaseCount('relay_payout_credits', 1);
    expect(app(GererPaieRelais::class)->solde($a))->toBe(['gagne' => 500, 'verse' => 200, 'solde' => 300]);
});

test('les opérations natives après migration restent signées et ne remplacent jamais le relecteur inconnu', function () {
    [$source, $a, , $id] = paieFictive();
    $source->table('submission_reviews')->delete();
    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    $agent = agentInterne('fondateur');
    $paie = app(GererPaieRelais::class);
    $gain = ['relay_id' => $a, 'amount_xaf' => 500, 'kind' => 'releve', 'source_id' => $id,
        'reason' => 'Doublon fictif', 'earned_on' => '2026-11-19'];
    expect(fn () => $paie->ajouterGain($agent, $gain))->toThrow(ValidationException::class);
    expect(fn () => $paie->annulerGain($agent, $id, 'Déjà partiellement versé'))->toThrow(ValidationException::class);
    $champs = ['relay_id' => $a, 'amount_xaf' => 100, 'paid_on' => '2026-11-21', 'envoi' => (string) Str::uuid(), 'reste_lu' => 300];
    $versement = $paie->enregistrerVersement($agent, $champs);
    expect($paie->enregistrerVersement($agent, $champs)->id)->toBe($versement->id);
    expect($paie->solde($a))->toBe(['gagne' => 500, 'verse' => 300, 'solde' => 200]);
    $champs['envoi'] = (string) Str::uuid();
    $champs['reste_lu'] = 200;
    $champs['amount_xaf'] = 200;
    $second = $paie->enregistrerVersement($agent, $champs);
    expect($paie->solde($a)['solde'])->toBe(0);
    $paie->annulerVersement($agent, $second->id, 'Test de reprise');
    expect($paie->solde($a)['solde'])->toBe(200);
    $natif = $paie->ajouterGain($agent, ['relay_id' => $a, 'amount_xaf' => 50, 'reason' => 'Autre travail fictif',
        'earned_on' => '2026-11-23', 'origin' => 'supabase_submission', 'source_reviewed_by' => $agent->id]);
    $this->assertDatabaseHas('relay_payout_credits', ['id' => $natif->id, 'origin' => 'laravel', 'recorded_by' => $agent->id, 'source_reviewed_by' => null]);
    expect(lancerLaReprise(['--ecrire' => true, '--reprendre' => true])[0])->toBe(1);
    expect($paie->solde($a))->toBe(['gagne' => 550, 'verse' => 300, 'solde' => 250]);
    $this->assertDatabaseHas('relay_payout_credits', ['id' => $id, 'origin' => 'supabase_submission', 'recorded_by' => null, 'source_reviewed_by' => null]);
    $this->assertDatabaseHas('relay_payout_transfers', ['id' => $second->id, 'cancelled_by' => $agent->id, 'recorded_by' => $agent->id]);
});
