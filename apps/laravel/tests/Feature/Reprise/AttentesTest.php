<?php

use App\Actions\Relais\SuiviReleves;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

function attenteFictive(Connection $source, string $auteur, string $statut = 'a_valider'): string
{
    $id = (string) Str::uuid();
    $source->table('field_submissions')->insert([
        'id' => $id, 'relay_id' => $auteur, 'taken_at' => '2026-11-18 07:00:00+01',
        'sign_name' => 'Enseigne fictive', 'status' => $statut, 'landmark' => 'Repère privé',
        'position' => '(11.91,-4.85)', 'levels' => '{primaire}',
    ]);

    return $id;
}

/** @return array{string,string} */
function preuveFictive(Connection $source, string $envoi, string $role = 'building', bool $jpeg = false): array
{
    $id = (string) Str::uuid();
    $chemin = "$envoi/$id.".($jpeg ? 'jpg' : 'webp');
    $image = imagecreatetruecolor(30, 20);
    ob_start();
    $jpeg ? imagejpeg($image) : imagewebp($image);
    $octets = ob_get_clean();
    Storage::disk('copie')->put($chemin, $octets);
    $source->table('field_submission_photos')->insert([
        'id' => $id, 'submission_id' => $envoi, 'role' => $role, 'storage_path' => $chemin,
        'mime' => $jpeg ? 'image/jpeg' : 'image/webp', 'width' => 30, 'height' => 20, 'bytes' => strlen($octets),
        'taken_at' => '2026-11-18 07:01:00+01', 'shows' => $jpeg ? null : '{building}',
    ]);

    return [$id, $chemin];
}

test('deux auteurs retrouvent chacun leurs envois une seule fois et seulement leurs propres pièces', function () {
    $source = Source::preparer();
    $a = Source::compte($source);
    $b = Source::compte($source);
    Source::relais($source, $a);
    Source::relais($source, $b);
    $sans = attenteFictive($source, $a);
    $refuse = attenteFictive($source, $a, 'refuse');
    $envoi = attenteFictive($source, $b);
    $source->table('field_submissions')->where('id', $envoi)->update(['direction_seen' => 'refus']);
    $source->table('prive.direction_contacts')->insert(['submission_id' => $envoi, 'said_note' => 'Refus privé']);
    $disque = Storage::fake('local');
    $copie = copieLocaleDeTest();
    [$id, $chemin] = preuveFictive($source, $envoi);
    [$jpeg, $nom] = preuveFictive($source, $envoi, 'brochure', true);
    $options = ['--medias' => $copie->path('')];

    [$code, $sortie] = lancerLaReprise($options);
    expect($code)->toBe(0);
    expect($sortie)->toContain('attentes | 2 | 2', 'originaux | 2 | 2', 'contacts_prives | 1 | 1')
        ->not->toContain('Refus privé', 'Repère privé', $chemin);
    $this->assertDatabaseCount('school_reports', 0);
    $this->assertDatabaseCount('school_report_photos', 0);
    $this->assertDatabaseCount('school_report_contacts', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
    expect($disque->allFiles())->toBe([]);

    foreach ([false, true] as $rejeu) {
        expect(lancerLaReprise($options + ['--ecrire' => true, '--reprendre' => $rejeu])[0])->toBe(0);
        $this->assertDatabaseCount('field_submissions', 3);
        $this->assertDatabaseCount('school_reports', 2);
        $this->assertDatabaseHas('school_reports', ['request_id' => $sans, 'author_id' => $a, 'status' => 'soumis', 'campus_id' => null]);
        $this->assertDatabaseCount('campuses', 0);
        $this->assertDatabaseCount('campus_media', 0);
        $this->assertDatabaseCount('relay_payout_credits', 0);
        expect($disque->allFiles())->toHaveCount(2);
    }

    $dossier = SchoolReport::where('request_id', $envoi)->sole();
    expect($dossier->evidence)->toMatchArray(['direction' => 'refus', 'niveaux' => ['primaire'], 'repere' => 'Repère privé']);
    expect($dossier->getRawOriginal('evidence'))->not->toContain('Repère privé');
    expect($dossier->photos()->findOrFail($id)->octets())->toBe($copie->get($chemin));
    expect($dossier->photos()->findOrFail($jpeg)->octets())->toBe($copie->get($nom));
    $contact = SchoolReportContact::sole();
    expect($contact->details)->toMatchArray(['note' => 'Refus privé', 'accord' => false, 'whatsapp' => null]);
    expect($contact->getRawOriginal('details'))->not->toContain('Refus privé');
    $suivi = app(SuiviReleves::class);
    $auteur = User::findOrFail($a);
    $autre = User::findOrFail($b);
    expect(array_column($suivi->lire($auteur), 'statut', 'id'))->toEqual([$sans => 'a_valider', $refuse => 'refuse']);
    expect($suivi->lire($auteur))->toHaveCount(2);
    expect(array_column($suivi->lire($autre), 'id'))->toBe([$envoi]);

    Route::middleware('web')->group(base_path('routes/terrain.php'));
    Route::getRoutes()->refreshNameLookups();
    $url = "/api/v1/moi/releves/$envoi/photos/$id";
    $this->actingAs($auteur)->getJson($url)->assertNotFound();
    $this->actingAs($autre)->get($url)->assertOk()->assertContent($copie->get($chemin));
    $this->getJson('/api/v1/moi/releves')->assertDontSee('Refus privé')->assertDontSee($chemin);
    $this->get("/photos/$id.webp")->assertNotFound();
    $dossier->status = 'refuse';
    $dossier->save();
    expect(array_column($suivi->lire($autre), 'statut'))->toBe(['refuse']);
});

test('une attente ambiguë bloque même à blanc sans recopier une pièce ni divulguer son chemin', function (string $cas) {
    $source = Source::preparer();
    $a = Source::compte($source);
    Source::relais($source, $a);
    $envoi = attenteFictive($source, $a);
    $disque = Storage::fake('local');
    $copie = copieLocaleDeTest();
    [, $nom] = preuveFictive($source, $envoi);
    $photos = $source->table('field_submission_photos');
    match ($cas) {
        'absente' => $copie->delete($nom),
        'illisible' => $copie->put($nom, str_repeat('x', strlen($copie->get($nom)))),
        'taille' => $photos->update(['width' => 31]),
        'chemin' => $photos->update(['storage_path' => '../photo.webp']),
        'suppression' => $source->table('prive.media_cleanup_queue')->insert(['storage_path' => $nom]),
        'publique' => $photos->update(['is_public' => true]),
        'réutilisée' => $source->table('public_campus_photos')->insert(['storage_path' => $nom, 'campus_id' => Source::site($source, Source::etablissement($source), ['publication' => 'publiee', 'public_number' => 670007, 'slug' => 'test'])]),
        'auteur suspendu' => $source->table('relais')->update(['statut' => 'suspendu']),
        'auteur absent' => $source->table('auth.users')->update(['deleted_at' => now()]),
        'non vérifié' => $source->table('auth.users')->update(['email_confirmed_at' => null]),
        'correction' => $source->table('field_submissions')->update(['kind' => 'correction']),
        'accord absent' => $source->table('prive.direction_contacts')->insert(['submission_id' => $envoi, 'role' => 'directeur', 'whatsapp' => '242060000000']),
    };

    foreach ([false, true] as $ecrire) {
        [$code, $sortie] = lancerLaReprise(['--medias' => $copie->path(''), '--ecrire' => $ecrire]);
        expect($code)->toBe(1);
        expect($sortie)->not->toContain($nom, $copie->path(''), 'Repère privé', '242060000000');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('import_snapshots', 0);
        expect($disque->allFiles())->toBe([]);
    }
})->with(['absente', 'illisible', 'taille', 'chemin', 'suppression', 'publique', 'réutilisée', 'auteur suspendu', 'auteur absent', 'non vérifié', 'correction', 'accord absent']);

test('le rejeu préserve une décision, une preuve ou une correction postérieure', function (string $cas) {
    $source = Source::preparer();
    $a = Source::compte($source);
    Source::relais($source, $a);
    $envoi = attenteFictive($source, $a);
    $disque = Storage::fake('local');
    $copie = copieLocaleDeTest();
    [, $nom] = preuveFictive($source, $envoi);
    $options = ['--medias' => $copie->path(''), '--ecrire' => true];
    expect(lancerLaReprise($options)[0])->toBe(0);
    $piece = SchoolReportPhoto::sole();
    $dossier = DB::table('school_reports');
    match ($cas) {
        'décision' => $dossier->update(['status' => 'examen']),
        'retrait' => $dossier->update(['status' => 'retire']),
        'preuve' => $dossier->update(['evidence' => 'illisible']),
        'dialogue' => $dossier->update(['dialogue' => encrypt('[{"texte":"Réponse privée"}]', false)]),
        'octets' => $disque->put($piece->path, 'modification'),
        'disparition' => $disque->delete($piece->path),
        'source' => $source->table('field_submission_photos')->update(['role' => 'entrance']),
        'métadonnées' => DB::table('school_report_photos')->update(['role' => 'brochure']),
    };
    $avant = $dossier->sole();
    $octets = $disque->get($piece->path);

    [$code, $sortie] = lancerLaReprise($options + ['--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->not->toContain($nom, 'Réponse privée');
    expect($dossier->sole())->toEqual($avant);
    expect($disque->get($piece->path))->toBe($octets);
    $this->assertDatabaseCount('activity_log', 1);
})->with(['décision', 'retrait', 'preuve', 'dialogue', 'octets', 'disparition', 'source', 'métadonnées']);

test('un échec après installation annule les originaux et rendus de cette seule tentative', function () {
    $source = Source::preparer();
    $site = Source::site($source, Source::etablissement($source), ['publication' => 'publiee', 'public_number' => 670007, 'slug' => 'test']);
    $source->table('campus_media')->insert(['campus_id' => $site, 'kind' => 'cover', 'source' => 'ecole', 'is_public' => true, 'storage_path' => 'test.png']);
    Storage::fake('local');
    $repertoire = copieLocaleDeTest()->path('');
    imagepng(imagecreatetruecolor(740, 370), $repertoire.'test.png');
    $a = Source::compte($source);
    Source::relais($source, $a);
    preuveFictive($source, attenteFictive($source, $a));
    $disque = Storage::disk('local');
    $disque->put('releves/ancien', 'intact');
    DB::unprepared("create function panne() returns trigger language plpgsql as $$
        begin raise exception 'panne'; end; $$;
        create trigger panne before insert on activity_log for each row execute function panne()");

    expect(lancerLaReprise(['--medias' => $repertoire, '--ecrire' => true])[0])->toBe(1);
    foreach (['users', 'school_reports', 'school_report_photos', 'campus_media', 'import_snapshots', 'activity_log'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($disque->allFiles())->toBe(['releves/ancien']);
    expect($disque->get('releves/ancien'))->toBe('intact');
});

test('un accord explicite reste privé et son retrait bloque même si aucun montant ne change', function () {
    $source = Source::preparer();
    $a = Source::compte($source);
    Source::relais($source, $a);
    $id = attenteFictive($source, $a);
    $source->table('field_submissions')->update(['direction_seen' => 'vue', 'position' => '(12,-4)', 'accuracy_m' => 5]);
    $contacts = $source->table('prive.direction_contacts');
    $contacts->insert(['submission_id' => $id, 'role' => 'directeur', 'contact_agreement' => true,
        'agreement_at' => '2026-11-18 07:10:00+00', 'whatsapp' => '242060000000']);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(0, $sortie);
    expect($sortie)->not->toContain('242060000000');
    $contact = SchoolReportContact::sole();
    expect($contact->details)->toMatchArray(['accord' => true, 'accordLe' => '2026-11-18 07:10:00+00', 'whatsapp' => '242060000000']);
    expect($contact->getRawOriginal('details'))->not->toContain('242060000000');
    expect(SchoolReport::sole()->evidence['precisionM'])->toBe(5);
    $contacts->delete();
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('source a changé');
    $this->assertDatabaseCount('activity_log', 1);
});

test('la copie bloque les liens symboliques et les destinations occupées sans écrire ailleurs', function (string $cas) {
    $source = Source::preparer();
    $a = Source::compte($source);
    Source::relais($source, $a);
    $envoi = attenteFictive($source, $a);
    $disque = Storage::fake('local');
    $copie = copieLocaleDeTest();
    $tiers = copieLocaleDeTest('tiers');
    [$id, $nom] = preuveFictive($source, $envoi);
    $tiers->put('temoin', $copie->get($nom));
    if ($cas === 'source') {
        $copie->delete($nom);
        symlink($tiers->path('temoin'), $copie->path($nom));
    } elseif ($cas === 'destination') {
        $disque->makeDirectory('releves');
        symlink($tiers->path(''), $disque->path("releves/$envoi"));
    } else {
        $disque->put("releves/$envoi/$id", 'précédent');
    }
    foreach ([false, true] as $ecrire) {
        expect(lancerLaReprise(['--ecrire' => $ecrire, '--medias' => $copie->path('')])[0])->toBe(1);
        $this->assertDatabaseCount('import_snapshots', 0);
        expect($tiers->allFiles())->toBe(['temoin']);
    }
    if ($cas === 'occupée') {
        expect($disque->get("releves/$envoi/$id"))->toBe('précédent');
    }
})->with(['source', 'destination', 'occupée']);

test('une image en file de suppression ne peut pas redevenir une couverture', function () {
    $source = Source::preparer();
    $site = Source::site($source, Source::etablissement($source), ['publication' => 'publiee', 'public_number' => 670007, 'slug' => 'test']);
    $source->table('campus_media')->insert(['campus_id' => $site, 'kind' => 'cover', 'source' => 'ecole', 'is_public' => true, 'storage_path' => 'test.png']);
    $source->table('prive.media_cleanup_queue')->insert(['storage_path' => 'test.png']);
    $disque = Storage::fake('local');
    $repertoire = copieLocaleDeTest()->path('');
    imagepng(imagecreatetruecolor(740, 370), $repertoire.'test.png');

    [$code, $sortie] = lancerLaReprise(['--medias' => $repertoire, '--ecrire' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('suppression')->not->toContain('test.png');
    $this->assertDatabaseCount('campus_media', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
    expect($disque->allFiles())->toBe([]);
});

test('un marqueur d’interruption protège les fichiers même si la source suivante n’a plus de photos', function (bool $ecrire) {
    Source::preparer();
    $disque = Storage::fake('local');
    $disque->put('.reprise-en-cours', 'À examiner');
    $disque->put('releves/preuve', 'Pièce antérieure');
    [$code, $sortie] = lancerLaReprise(['--ecrire' => $ecrire]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Reprise interrompue');
    expect($disque->get('.reprise-en-cours'))->toBe('À examiner');
    expect($disque->get('releves/preuve'))->toBe('Pièce antérieure');
    $this->assertDatabaseCount('import_snapshots', 0);
})->with([false, true]);

test('une erreur de confirmation après validation ne détruit pas les pièces enregistrées', function () {
    $source = Source::preparer();
    $a = Source::compte($source);
    Source::relais($source, $a);
    $envoi = attenteFictive($source, $a);
    $disque = Storage::fake('local');
    $copie = copieLocaleDeTest();
    [$id, $chemin] = preuveFictive($source, $envoi);
    $options = ['--ecrire' => true, '--medias' => $copie->path('')];
    Event::listen(TransactionCommitted::class, function ($evenement) use ($disque) {
        if ($evenement->connectionName === 'pgsql' && $disque->exists('.reprise-en-cours')) {
            throw new RuntimeException('Confirmation interrompue');
        }
    });
    [$code, $sortie] = lancerLaReprise($options);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Validation SQL à confirmer');
    $this->assertDatabaseCount('import_snapshots', 1);
    $this->assertDatabaseCount('school_report_photos', 1);
    $disque->assertExists('.reprise-en-cours');
    expect(SchoolReportPhoto::query()->findOrFail($id)->octets())->toBe($copie->get($chemin));
    [$code, $sortie] = lancerLaReprise($options + ['--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Reprise interrompue');
    $this->assertDatabaseCount('activity_log', 1);
});

test('les Lucioles passent de la file reprise à une publication décidée puis à un retrait sans réouverture', function () {
    $source = Source::preparer();
    $auteur = Source::compte($source);
    Source::relais($source, $auteur);
    $envoi = attenteFictive($source, $auteur);
    $nom = 'Collège fictif des Lucioles 27A';
    $source->table('field_submissions')->where('id', $envoi)->update([
        'sign_name' => $nom, 'school_kind' => 'privee', 'position' => '(11.92500,-4.79105)',
        'accuracy_m' => 12, 'levels' => '{college}', 'direction_seen' => 'absente',
    ]);
    Storage::fake('local');
    $copie = copieLocaleDeTest();
    [$id, $chemin] = preuveFictive($source, $envoi, 'signboard');
    $options = ['--ecrire' => true, '--medias' => $copie->path('')];
    expect(lancerLaReprise($options)[0])->toBe(0);
    $rapport = SchoolReport::query()->sole();
    $relais = User::query()->findOrFail($auteur);
    $suivi = fn () => collect(app(SuiviReleves::class)->lire($relais))->sole();
    expect($suivi())->toMatchArray(['id' => $envoi, 'statut' => 'a_valider', 'pageEnLigne' => null]);
    $this->get('/ecoles/?q=Lucioles')->assertOk()->assertDontSee($nom);
    $this->assertDatabaseCount('campuses', 0);
    $agent = agentInterne('fondateur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $this->get(route('admin.signalements.examiner', $rapport))->assertOk()->assertSeeText($nom);
    $decision = ['revision' => 1, 'geste' => 'creer', 'nom' => $nom, 'message' => 'Merci pour le relevé.',
        'type' => 'privee', 'ville' => 'Pointe-Noire', 'compare' => '1', 'cycles' => ['college'],
        'latitude' => '-4.79105', 'longitude' => '11.92500', 'visite' => '2026-11-18', 'repere' => 'Portail fictif'];
    $this->post(route('admin.signalements.decider', $rapport), $decision)->assertSessionHasNoErrors()->assertRedirect();
    $this->post(route('admin.signalements.decider', $rapport), $decision)->assertConflict();
    $site = Campus::query()->sole();
    expect($site->publication)->toBe(Publication::Publiee);
    expect($suivi())->toMatchArray(['id' => $envoi, 'statut' => 'accepte', 'pageEnLigne' => $site->public_number]);
    $this->assertDatabaseCount('relay_payout_credits', 0);
    auth()->logout();
    $url = $site->refresh()->adressePublique().'/';
    $this->get($url)->assertOk()->assertSeeText($nom)->assertSeeText('Portail fictif')
        ->assertDontSee('Repère privé')->assertDontSee($id)->assertDontSee($auteur);
    $this->get('/ecoles/?q=Lucioles')->assertOk()->assertSeeText($nom);
    $this->getJson('/carte/ecoles.geojson?q=Lucioles')->assertJsonPath('features.0.geometry.coordinates', [11.925, -4.79105]);
    $this->get("/photos/$id.webp")->assertNotFound();
    expect($suivi()['pageEnLigne'])->toBe($site->public_number);

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.publication.retirer', $site), [
        'version' => $site->page_version, 'motif' => 'Retrait fictif après la recette',
    ])->assertSessionHasNoErrors()->assertRedirect();
    auth()->logout();
    [$code, $sortie] = lancerLaReprise($options + ['--reprendre' => true]);
    expect($code)->toBe(1);
    expect($sortie)->toContain('Écart');
    $this->get($url)->assertNotFound();
    $this->get("/ecoles/$site->public_number/")->assertNotFound();
    $this->get('/ecoles/?q=Lucioles')->assertOk()->assertDontSee($nom);
    $this->getJson('/carte/ecoles.geojson?q=Lucioles')->assertJsonCount(0, 'features');
    expect($suivi())->toMatchArray(['id' => $envoi, 'statut' => 'accepte', 'pageEnLigne' => null]);
    $this->assertDatabaseCount('relay_payout_credits', 0);
    $this->assertDatabaseCount('relay_payout_transfers', 0);
    expect(SchoolReportPhoto::query()->findOrFail($id)->octets())->toBe($copie->get($chemin));
});
