<?php

use App\Actions\Reprise\GenererWebp;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\Institution;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

test('un logo est commun à l’établissement et la galerie reste propre à chaque site', function () {
    $ecole = Institution::factory()->create();
    $logo = CampusMedia::factory()->create(['kind' => 'logo', 'campus_id' => null, 'institution_id' => $ecole->id]);
    expect($ecole->media()->actifs()->sole()->id)->toBe($logo->id);
    refuseParLaBase(fn () => CampusMedia::factory()->create(['kind' => 'gallery', 'campus_id' => null, 'institution_id' => $ecole->id]));
    expect($logo->toArray())->not->toHaveKeys(['storage_path', 'thumb_path']);
});

/** @return array{Connection,string,string,string,string} */
function imagesFictives(): array
{
    $source = Source::preparer();
    $ecole = Source::etablissement($source);
    $centre = Source::site($source, $ecole, ['publication' => 'publiee', 'public_number' => 670001, 'slug' => 'centre']);
    $rive = Source::site($source, $ecole, ['publication' => 'publiee', 'public_number' => 670002, 'slug' => 'rive']);
    Storage::fake('local');
    $fichiers = copieLocaleDeTest('releves');
    $image = imagecreatetruecolor(740, 370);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 72, 32));
    ob_start();
    imagepng($image);
    $original = ob_get_clean().'META-PRIVEES';
    foreach (['couverture', 'logo', 'galerie', 'enseigne'] as $nom) {
        $fichiers->put("ecoles/$nom.png", $original);
    }
    $source->table('campus_media')->insert([
        'campus_id' => $centre, 'kind' => 'cover', 'subject' => 'batiment', 'source' => 'ecole', 'is_public' => true,
        'storage_path' => 'ecoles/couverture.png', 'thumb_path' => 'ecoles/miniature-privee.png', 'caption' => 'La cour',
        'alt_text' => 'Cour de l’école fictive', 'taken_at' => '2026-09-10 15:10:00+01',
    ]);

    return [$source, $centre, $rive, $ecole, $fichiers->path('')];
}

test('la copie des images ne lie que les fichiers autorisés du bon propriétaire et régénère ses deux tailles en WebP', function () {
    [$source, $centre, $rive, $ecole, $repertoire] = imagesFictives();
    $source->table('campus_media')->insert([
        'institution_id' => $ecole, 'kind' => 'logo', 'subject' => 'logo', 'is_public' => true, 'storage_path' => 'ecoles/logo.png',
    ]);
    $source->table('campus_media')->insert([
        'campus_id' => $centre, 'kind' => 'gallery', 'subject' => 'cour', 'is_public' => true, 'storage_path' => 'ecoles/galerie.png',
    ]);
    $source->table('campus_media')->insert([
        'campus_id' => $centre, 'kind' => 'gallery', 'is_public' => false, 'storage_path' => 'ecoles/prive.png',
    ]);
    $source->table('public_campus_photos')->insert([
        ['campus_id' => $centre, 'storage_path' => 'ecoles/couverture.png'],
        ['campus_id' => $rive, 'storage_path' => 'ecoles/enseigne.png'],
    ]);
    foreach ([$centre, $rive] as $site) {
        $source->table('public_campus_posts')->insert([
            'campus_id' => $site, 'kind' => 'actualite', 'title' => 'La rentrée', 'published_on' => '2026-09-10',
            'media_path' => 'ecoles/galerie.png', 'media_caption' => 'La cour du centre',
        ]);
    }

    $avant = Source::instantane($source);
    $disque = Storage::disk('local');
    [$code] = lancerLaReprise(['--medias' => $repertoire]);
    expect($code)->toBe(0);
    $this->assertDatabaseCount('campus_media', 0);
    expect($disque->allFiles())->toBe([]);

    foreach ([false, true] as $reprendre) {
        [$code, $sortie] = lancerLaReprise(['--medias' => $repertoire, '--ecrire' => true, '--reprendre' => $reprendre]);
        expect($code)->toBe(0);
        expect($sortie)->not->toContain('ecoles/', $repertoire, 'La cour');
        expect($sortie)->toContain($reprendre ? 'fichiers | 8 | 0 | 8 | 0 | 0' : 'fichiers | 8 | 8 | 0 | 0 | 0');
        $this->assertDatabaseCount('campus_media', 4);
        expect($disque->allFiles())->toHaveCount(8);
    }

    expect(Source::instantane($source))->toBe($avant);
    $site = Campus::query()->findOrFail($centre);
    $voisin = Campus::query()->findOrFail($rive);
    $couverture = $site->media()->where('kind', 'cover')->sole();
    expect($site->institution->media()->sole()->kind)->toBe('logo');
    expect($site->posts[0]['media_code'])->toBe($site->media()->where('kind', 'gallery')->sole()->public_code);
    expect($site->posts[0])->not->toHaveKey('media_path');
    expect($voisin->posts[0])->toMatchArray(['media_code' => null, 'media_caption' => null]);
    expect($voisin->media()->sole()->kind)->toBe('signboard');
    $this->get('/medias/'.$couverture->id.'-couverture.webp')->assertMovedPermanently()
        ->assertRedirect(route('annuaire.media', [$site->public_number, $couverture->public_code, 'grand']));
    $this->get('/photos/'.$couverture->id.'.webp')->assertNotFound();
    $this->get('/photos/vignettes/'.$voisin->media()->sole()->id.'-carree.webp')->assertMovedPermanently();
    expect($couverture->alt_text)->toBe('Cour de l’école fictive');
    expect($couverture->taken_at->toDateTimeString())->toBe('2026-09-10 14:10:00');
    foreach (['storage_path' => 'sha256', 'thumb_path' => 'thumb_sha256'] as $cle => $empreinte) {
        $contenu = $disque->get($couverture->{$cle});
        expect($couverture->{$cle})->toStartWith('annuaire/')->not->toContain('ecoles/', $centre);
        expect($contenu)->not->toContain('META-PRIVEES');
        expect(hash('sha256', $contenu))->toBe($couverture->{$empreinte});
        [$largeur, $hauteur, $type] = getimagesizefromstring($contenu);
        expect($type)->toBe(IMAGETYPE_WEBP);
        // La couverture s'affiche en large : son aperçu garde les 740 px de l'original.
        expect([$largeur, $hauteur])->toBe([740, 370]);
    }
    expect(array_slice(getimagesizefromstring($disque->get($site->media()->where('kind', 'gallery')->sole()->thumb_path)), 0, 2))->toBe([440, 220]);
    expect(Storage::disk('releves')->get('ecoles/couverture.png'))->toContain('META-PRIVEES');
});

test('la reprise refuse une image absente, malformée ou hors du répertoire sans révéler de chemin', function (string $cas) {
    [$source, , , , $repertoire] = imagesFictives();
    $fichier = 'ecoles/couverture.png';
    $options = ['--ecrire' => true, '--medias' => $repertoire];
    match ($cas) {
        'sans répertoire' => $options = ['--ecrire' => true],
        'chemin relatif' => $options['--medias'] = '.',
        'fichier absent' => Storage::disk('releves')->delete($fichier),
        'fausse image' => Storage::disk('releves')->put($fichier, '<svg onload="interdit()">'),
        'traversée' => $source->table('campus_media')->update(['storage_path' => 'ecoles/../ecoles/couverture.png']),
        'lien' => (function () use ($repertoire, $source): void {
            symlink($repertoire.'ecoles/couverture.png', $repertoire.'ecoles/lien.png');
            $source->table('campus_media')->update(['storage_path' => 'ecoles/lien.png']);
        })(),
    };

    [$code, $sortie] = lancerLaReprise($options);
    expect($code)->toBe(1);
    expect($sortie)->not->toContain($repertoire, 'ecoles/', 'couverture.png');
    $this->assertDatabaseCount('campuses', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with(['sans répertoire', 'chemin relatif', 'fichier absent', 'fausse image', 'traversée', 'lien']);

test('un rejeu ne rétablit jamais une image manquante ou modifiée', function (bool $supprimee) {
    [, , , , $repertoire] = imagesFictives();
    $options = ['--ecrire' => true, '--medias' => $repertoire];
    expect(lancerLaReprise($options)[0])->toBe(0);
    $chemin = CampusMedia::query()->sole()->thumb_path;
    $disque = Storage::disk('local');
    $supprimee ? $disque->delete($chemin) : $disque->put($chemin, 'Modification');

    expect(lancerLaReprise($options + ['--reprendre' => true])[0])->toBe(1);
    if ($supprimee) {
        $disque->assertMissing($chemin);
    } else {
        expect($disque->get($chemin))->toBe('Modification');
    }
})->with([true, false]);

test('une erreur de journalisation annule la copie locale et laisse les autres fichiers intacts', function () {
    [, , , , $repertoire] = imagesFictives();
    $disque = Storage::disk('local');
    $disque->put('annuaire/precedent.webp', 'Intact');
    DB::unprepared("create function simuler_erreur_journal() returns trigger language plpgsql as $$
        begin raise exception 'journal'; end; $$;
        create trigger erreur_journal before insert on activity_log for each row execute function simuler_erreur_journal()");

    expect(lancerLaReprise(['--medias' => $repertoire, '--ecrire' => true])[0])->toBe(1);
    $this->assertDatabaseCount('campuses', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
    expect($disque->allFiles())->toBe(['annuaire/precedent.webp']);
    expect($disque->get('annuaire/precedent.webp'))->toBe('Intact');
});

test('aucun fichier cible préexistant ne peut être écrasé même s’il porte le nom exact de la future image', function () {
    [$source, , , , $repertoire] = imagesFictives();
    $disque = Storage::disk('local');
    $id = $source->table('campus_media')->sole()->id;
    $code = 'm-'.substr(hash('sha256', 'image:'.$id), 0, 20);
    $rendus = (new GenererWebp)->handle($repertoire.'ecoles/couverture.png', CampusMedia::grandCote('cover'));
    $chemin = 'annuaire/'.$code.'-apercu-'.hash('sha256', $rendus['apercu']).'.webp';
    $disque->put($chemin, 'À conserver');

    foreach ([false, true] as $ecriture) {
        [$retour, $sortie] = lancerLaReprise(['--medias' => $repertoire, '--ecrire' => $ecriture]);
        expect($retour)->toBe(1);
        expect($sortie)->toContain('déjà occupée');
        expect($disque->allFiles())->toBe([$chemin]);
        expect($disque->get($chemin))->toBe('À conserver');
        $this->assertDatabaseCount('campus_media', 0);
    }
});
