<?php

use App\Actions\Reprise\LireMessages;
use App\Actions\Reprise\RapportDeReprise;
use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Exceptions\RepriseImpossible;
use App\Models\PublicRequest;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

function sourceAvecRetrait(): Connection
{
    $source = Source::preparer();
    $campus = Source::site($source, Source::etablissement($source));
    $id = $source->table('prive.public_requests')->insertGetId([
        'reference' => 'R-PR82-DB63', 'kind' => 'retrait', 'state' => 'ouverte', 'campus_id' => $campus,
        'received_at' => '2026-11-17 01:22:13+01', 'opened_at' => '2026-11-19 08:04:00+01',
        'reply_channel' => 'email', 'reply_state' => 'a_faire', 'current_revision' => 2,
        'opened_revision' => 2, 'row_version' => 3,
    ]);
    foreach ([1 => 'masquer', 2 => 'Détail confidentiel'] as $revision => $texte) {
        $source->table('prive.public_request_versions')->insert([
            'request_id' => $id, 'revision' => $revision, 'content' => json_encode([
                'contact' => 'essai@exemple.test', 'reply' => 'email', 'removal' => 'photo', 'removal_details' => $texte,
            ], JSON_THROW_ON_ERROR),
        ]);
    }
    $source->table('prive.public_request_events')->insert(['request_id' => $id, 'what' => 'ouverte']);
    $source->table('prive.public_request_removals')->insert([
        'request_id' => $id, 'outcome' => 'concernee', 'check_kind' => 'direction',
        'checked_at' => '2026-11-19 08:05:00+01', 'targets' => '{photo}', 'target_campus_id' => $campus,
    ]);
    $source->table('prive.public_request_notices')->insert([
        'request_id' => $id, 'state' => 'en_cours', 'attempts' => 2,
    ]);

    return $source;
}

it('chiffre chaque version et préserve le suivi du retrait sans relancer le courrier d’une ancienne copie', function () {
    $source = sourceAvecRetrait();
    $site = $source->table('public.campuses')->sole();
    $lignes = (new LireMessages)->handle($source, new RapportDeReprise, [$site->id => (array) $site]);

    app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    $brut = DB::table('public_requests')->sole();
    expect((string) $brut->versions)->not->toContain('exemple.test', 'confidentiel', 'masquer');
    expect(LireMessages::verifier($lignes[0], $brut))->toBeTrue();
    $brut->handling = 'illisible';
    expect(LireMessages::verifier($lignes[0], $brut))->toBeFalse();
    $message = PublicRequest::query()->sole();
    expect($message->contenu())->toMatchArray(['coordonnee' => 'essai@exemple.test', 'precision' => 'Détail confidentiel']);
    expect($message->versions[1]['content']['precision'])->toBe('masquer');
    expect($message->handling['events'][0]['what'])->toBe('ouverte');
    expect($message->handling['removal'])->toMatchArray(['targets' => ['photo'], 'check_kind' => 'direction']);
    expect($message->notice_due_at)->toBeNull();
    expect($message->received_at->toDateTimeString())->toBe('2026-11-17 00:22:13');
});

it('refuse une reprise où la dernière version de la demande de retrait manque', function () {
    $source = sourceAvecRetrait();
    $site = $source->table('public.campuses')->sole();
    $source->table('prive.public_request_versions')->where('revision', 2)->delete();

    expect(fn () => (new LireMessages)->handle($source, new RapportDeReprise, [$site->id => (array) $site]))
        ->toThrow(RepriseImpossible::class, 'Message incomplet');
});

it('reprend les messages deux fois à l’identique et refuse une source modifiée', function () {
    $source = sourceAvecRetrait();
    $avant = Source::instantane($source);
    $action = app(ReprendreDepuisSupabase::class);
    $essai = $action->handle(false, false, false, fn () => null);

    $this->assertDatabaseCount('public_requests', 0);
    expect(implode("\n", $essai->lignes(true)))->not->toContain('exemple.test', 'confidentiel');
    $action->handle(true, false, false, fn () => null);
    $bilan = $action->handle(true, true, false, fn () => null)->bilan();
    expect($bilan['messages'])->toMatchArray(['lus' => 1, 'deja_presents' => 1, 'non_resolus' => 0]);
    $this->assertDatabaseCount('public_requests', 1);
    expect(Source::instantane($source))->toBe($avant);
    $source->table('prive.public_request_removals')->update(['outcome' => 'impossible']);
    expect(fn () => $action->handle(true, true, false, fn () => null))->toThrow(RepriseImpossible::class);
});
