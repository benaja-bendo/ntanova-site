<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

/** @return array{Connection,string,string} */
function copieMediasPrives(): array
{
    $source = Source::preparer();
    $site = Source::site($source, Source::etablissement($source), ['publication' => 'publiee', 'public_number' => 650001, 'slug' => 'temoin']);
    $auteur = Source::compte($source);
    Source::relais($source, $auteur);
    $envoi = (string) Str::uuid();
    $source->table('field_submissions')->insert(['id' => $envoi, 'relay_id' => $auteur, 'taken_at' => now(), 'status' => 'refuse', 'sign_name' => 'École fictive']);
    $source->table('field_submission_photos')->insert(['submission_id' => $envoi, 'role' => 'building', 'storage_path' => 'clos.webp']);
    $source->table('campus_media')->insert(['campus_id' => $site, 'kind' => 'gallery', 'storage_path' => 'prive.webp', 'thumb_path' => 'absent.webp']);
    $source->table('prive.media_cleanup_queue')->insert(['storage_path' => 'retire.webp']);
    Storage::fake('local');
    $copie = copieLocaleDeTest();
    foreach (['clos.webp', 'retire.webp', 'prive.webp', 'autre/aucun.webp'] as $nom) {
        $copie->put($nom, 'Octets fictifs hors transfert');
    }

    return [$source, $copie->path(''), $site];
}

test('la copie rapproche registre, références et fichiers, sans transférer ni exposer un original privé', function () {
    [$source, $dossier] = copieMediasPrives();
    $source->unprepared("create schema if not exists storage;
        create table storage.objects (name text, bucket_id text);
        insert into storage.objects values ('prive.webp','releves'),('seul.webp','releves'),('ailleurs.webp','autre')");
    try {
        foreach ([false, true] as $rejeu) {
            $rapport = app(ReprendreDepuisSupabase::class)->handle(true, $rejeu, false, fn () => null, $dossier);
            expect($rapport->nombres())->toMatchArray([
                'stock.fichiers' => 4, 'stock.absents' => 2, 'stock.miniatures' => 1,
                'stock.sans_reference' => 1, 'stock.catalogue_prive' => 1, 'stock.originaux_hors_attentes' => 1,
                'stock.retraits_presents' => 1, 'stock.suppressions' => 1, 'stock.objets_seuls' => 1, 'stock.hors_registre' => 2,
            ]);
            expect(implode("\n", $rapport->lignes(true)))->not->toContain('.webp', $dossier, 'Octets fictifs');
            expect(Storage::disk('local')->allFiles())->toBe([]);
            $this->assertDatabaseCount('campus_media', 0);
            $this->assertDatabaseCount('school_report_photos', 0);
            expect(json_encode(DB::table('activity_log')->get()))->not->toContain('.webp', $dossier);
        }
    } finally {
        $source->unprepared('drop table storage.objects');
    }
});

test('la reprise signale toute évolution du stock privé même à effectifs constants', function (string $cas) {
    [$source, $dossier] = copieMediasPrives();
    $options = ['--ecrire' => true, '--medias' => $dossier];
    expect(lancerLaReprise($options)[0])->toBe(0);
    $copie = Storage::disk('copie');
    match ($cas) {
        'nouveaux octets' => $copie->put('prive.webp', 'Autres octets'),
        'autre dossier' => $source->table('campus_media')->update(['campus_id' => Str::uuid()]),
        'retrait' => $source->table('prive.media_cleanup_queue')->update(['storage_path' => 'prive.webp']),
        'orphelin' => $copie->move('autre/aucun.webp', 'autre/bis.webp'),
        'clos' => $copie->delete('clos.webp'),
        'fichier retrouvé' => $copie->put('absent.webp', 'Retrouvé'),
    };
    [$code, $sortie] = lancerLaReprise($options + ['--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('source a changé')->not->toContain('.webp', $dossier);
    expect(Storage::disk('local')->allFiles())->toBe([]);
    $this->assertDatabaseCount('activity_log', 1);
})->with(['nouveaux octets', 'autre dossier', 'retrait', 'orphelin', 'clos', 'fichier retrouvé']);

test('les chemins protégés ne peuvent pas devenir publics ou faire sortir de la copie', function (string $cas) {
    [$source, $dossier, $site] = copieMediasPrives();
    match ($cas) {
        'lien' => symlink($dossier.'clos.webp', $dossier.'lien.webp'),
        'lien physique' => link($dossier.'clos.webp', $dossier.'lien.webp'),
        'traversée' => $source->table('campus_media')->update(['thumb_path' => '../interdit.webp']),
        'conflit' => (function () use ($source, $dossier, $site): void {
            imagewebp(imagecreatetruecolor(300, 240), $dossier.'prive.webp');
            $source->table('public_campus_photos')->insert(['storage_path' => 'prive.webp', 'campus_id' => $site]);
        })(),
    };
    [$code, $sortie] = lancerLaReprise(['--medias' => $dossier, '--ecrire' => true]);
    expect($code)->toBe(1);
    expect($sortie)->not->toContain('.webp', $dossier, 'Octets fictifs');
    expect(Storage::disk('local')->allFiles())->toBe([]);
    $this->assertDatabaseCount('import_snapshots', 0);
    $this->assertDatabaseCount('campuses', 0);
})->with(['lien', 'lien physique', 'traversée', 'conflit']);
