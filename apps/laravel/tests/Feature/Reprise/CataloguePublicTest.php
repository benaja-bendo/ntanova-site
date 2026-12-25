<?php

use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\Criteres;
use App\Actions\Reprise\AnalyserLaSource;
use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Exceptions\RepriseImpossible;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

/** @return array{Connection,string,string,string,string} */
function catalogueFictif(): array
{
    $source = Source::preparer();
    $ecole = Source::etablissement($source, ['acronym' => 'ECT', 'founded_year' => 1995,
        'website_url' => 'https://ecole.exemple.test', 'facebook_url' => 'https://facebook.com/exemple-prive']);
    $centre = Source::site($source, $ecole, [
        'public_number' => 680001, 'slug' => 'campus-centre', 'publication' => 'publiee', 'shifts' => '{matin}',
        'profile_source' => 'ecole', 'profile_declared_on' => '2026-09-10', 'curriculum_note' => 'Cours par groupes',
        'languages_source' => 'ecole', 'languages_declared_on' => '2026-09-10',
        'located_at' => '2026-10-10 14:30:00+01', 'position_source' => 'relais', 'position' => '(15.28,-4.24)',
        'verification_state' => 'verifiee', 'verified_on' => '2026-09-21', 'teaching_languages' => '{anglais,francais}',
        'public_phone' => '242000000000', 'public_phone_agreed_on' => '2026-09-04', 'sign_phone' => '242000000001',
        'show_openings_public' => true, 'show_class_sizes_public' => true,
    ]);
    $rive = Source::site($source, $ecole, [
        'public_number' => 680002, 'slug' => 'campus-rive', 'publication' => 'publiee',
        'public_phone' => '242000000007', 'sign_phone' => '242000000008',
    ]);
    $source->table('prive.revision_visible')->insert([
        'campus_id' => $centre, 'shifts' => '{soir}', 'public_phone' => '242000000001', 'public_phone_agreed_on' => '2026-09-20',
        'shifts_source' => 'administration', 'shifts_declared_on' => '2026-07-14',
        'statement_body' => 'Mot fictif de la direction', 'statement_stated_on' => '2026-09-17',
        'facts' => '[{"key":"eau","value":"oui","source":"terrain","observed_on":"2026-09-10","prive":"hors de la vue"}]',
        'contact_deadlines' => '[{"school_year":"2027","deadline":"2027-01-15","declared_on":"2026-09-10"}]',
    ]);
    $cycle = (string) Str::uuid();
    $formation = (string) Str::uuid();
    $source->table('education_domains')->insert(['id' => 8, 'slug' => 'langues', 'name' => 'Langues']);
    $source->table('campus_cycles')->insert(['id' => $cycle, 'campus_id' => $centre, 'cycle' => 'autre_formation']);
    $source->table('campus_cycles')->insert(['campus_id' => $rive, 'cycle' => 'primaire']);
    $source->table('campus_programs')->insert([
        'id' => $formation, 'campus_cycle_id' => $cycle, 'title' => 'Anglais du soir',
        'duration_years' => 1.5, 'domain_id' => 8, 'rhythms' => '{soir,weekend}', 'diploma' => 'certificat',
        'admission_level' => 'Débutant', 'selection' => 'entretien', 'application_fee_xaf' => 4500,
        'details_declared_on' => '2026-09-10', 'accepted_bac_tracks' => '{a,c}',
    ]);
    $source->table('campus_fees')->insert([
        'campus_id' => $centre, 'cycle' => 'autre_formation', 'program_id' => $formation,
        'minimum' => 18000, 'maximum' => 18000, 'declared_on' => '2026-09-10', 'confirmed_on' => '2026-09-12',
        'billed_months' => 9, 'registration' => 0, 're_registration' => 500, 'canteen' => 300, 'canteen_period' => 'jour',
        'school_year' => '2026–2027', 'evidence' => 'prospectus', 'proof_photo_id' => Str::uuid(),
    ]);

    return [$source, $centre, $rive, $cycle, $formation];
}

test('la copie ne lit que les révisions servies et les accords datés, y compris au second passage', function () {
    [$source, $centre, $rive, $cycle, $formation] = catalogueFictif();
    $source->table('campus_fees')->insert([
        'campus_id' => $rive, 'cycle' => 'primaire', 'minimum' => 99999, 'declared_on' => '2026-09-10',
    ]);
    $empreinte = Source::instantane($source);
    $reprise = app(ReprendreDepuisSupabase::class);
    $reprise->handle(false, false, false, fn () => null);
    $this->assertDatabaseCount('campus_programs', 0);
    $this->assertDatabaseCount('campuses', 0);

    $premier = $reprise->handle(true, false, false, fn () => null);
    $second = $reprise->handle(true, true, false, fn () => null);
    expect(Source::instantane($source))->toBe($empreinte);
    expect($premier->bilan()['frais'])->toMatchArray(['lus' => 2, 'repris' => 1, 'a_part' => 1, 'non_resolus' => 0]);
    expect($second->bilan()['formations'])->toMatchArray(['lus' => 1, 'deja_presents' => 1, 'non_resolus' => 0]);
    expect($second->bilan()['cycles'])->toMatchArray(['lus' => 2, 'deja_presents' => 2]);
    $site = Campus::query()->findOrFail($centre);
    expect($site->institution->acronym)->toBe('ECT');
    expect($site->institution->website_url)->toBe('https://ecole.exemple.test');
    expect($site->institution->facebook_url)->toBeNull();
    expect($site->located_at->toDateTimeString())->toBe('2026-10-10 13:30:00');
    expect($site->teaching_languages)->toBe(['anglais', 'francais']);
    expect($site->shifts)->toBe(['soir']);
    expect($site->shifts_source)->toBe('administration');
    expect($site->shifts_declared_on)->toBe('2026-07-14');
    expect($site->languages_source)->toBe('ecole');
    expect($site->languages_declared_on)->toBe('2026-09-10');
    expect($site->facts[0])->toMatchArray(['key' => 'eau', 'value' => 'oui'])->not->toHaveKey('prive');
    expect($site->public_phone)->toBe('242000000001');
    expect($site->signboard_phone)->toBe('242000000001');
    expect($site->public_phone_agreed_on)->toBe('2026-09-20');
    expect($site->astro_public_phone_agreed_on)->toBe('2026-09-04');
    $this->assertDatabaseHas('campuses', ['id' => $rive, 'signboard_phone' => '242000000008', 'public_phone' => null]);
    $this->assertDatabaseCount('publication_agreements', 0);
    $this->assertDatabaseCount('page_confirmations', 0);
    $this->assertDatabaseHas('campus_cycles', ['id' => $cycle, 'campus_id' => $centre]);
    $offre = $site->programs()->sole();
    expect($offre->id)->toBe($formation);
    expect($offre->origin)->toBe('admin');
    expect($offre->public_code)->toMatch('/^[a-z0-9-]+$/')->not->toBe($formation);
    expect($offre->application_fee_xaf)->toBeNull();
    expect($offre->schedules)->toBe(['soir', 'weekend']);
    expect($offre->duration)->toBe(1.5);
    expect($offre->duration_unit)->toBe('annee');
    expect($offre->domain)->toBe('langues');
    expect($offre->toArray())->not->toHaveKey('accepted_bac_tracks');
    $prix = $site->fees()->actifs()->sole();
    expect($prix->texte())->toContain(fcfa('18 000 FCFA par mois'), '9 mois facturés', fcfa('Inscription 0 FCFA'),
        fcfa('Réinscription 500 FCFA'), fcfa('Cantine 300 FCFA par jour'));
    expect($prix->toArray())->not->toHaveKey('proof_photo_id');
    $this->assertDatabaseCount('campus_fees', 1);
});

test('un retrait source ou une correction cible interdit tout rejeu de l’ancienne réponse', function (bool $sourceModifiee) {
    [$source, $centre, , , $formation] = catalogueFictif();
    $reprise = app(ReprendreDepuisSupabase::class);
    $reprise->handle(true, false, false, fn () => null);
    if ($sourceModifiee) {
        $source->table('campuses')->where('id', $centre)->update(['publication' => 'retiree', 'retired_at' => now()]);
    } else {
        CampusProgram::query()->whereKey($formation)->update(['retired_at' => now()]);
    }

    expect(fn () => $reprise->handle(true, true, false, fn () => null))
        ->toThrow(RepriseImpossible::class, $sourceModifiee ? 'La source a changé' : 'Écart de contenu');
    if (! $sourceModifiee) {
        expect(CampusProgram::query()->actifs()->exists())->toBeFalse();
    }
})->with([true, false]);

test('les cycles ambigus et les liens entre sites sont isolés sans inventer d’offre', function () {
    [$source, $centre, $rive, , $formation] = catalogueFictif();
    $source->table('campus_cycles')->insert(['campus_id' => $rive, 'cycle' => 'primaire']);
    $source->table('campus_programs')->insert(['campus_cycle_id' => Str::uuid(), 'title' => 'Orpheline']);
    $source->table('campus_fees')->insert([
        'campus_id' => $rive, 'cycle' => 'primaire', 'minimum' => 15000,
        'program_id' => $formation, 'declared_on' => '2026-09-10', 'confirmed_on' => '2026-09-11',
    ]);
    $bilan = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->bilan();

    expect($bilan['cycles'])->toMatchArray(['lus' => 3, 'a_part' => 2, 'repris' => 1]);
    expect($bilan['formations'])->toMatchArray(['lus' => 2, 'a_part' => 1, 'repris' => 1]);
    expect($bilan['frais'])->toMatchArray(['lus' => 2, 'a_part' => 1, 'repris' => 1]);
    $this->assertDatabaseMissing('campus_fees', ['campus_id' => $rive]);
    $this->assertDatabaseHas('campus_fees', ['campus_id' => $centre, 'program_id' => $formation]);
    $this->assertDatabaseHas('import_exceptions', ['family' => 'formations']);
});

test('un doublon explicitement fusionné conserve son lien court et aucun site retiré ne publie ses rubriques', function () {
    [$source, $centre, $rive] = catalogueFictif();
    $source->table('campuses')->where('id', $rive)->update(['publication' => 'retiree', 'retired_at' => now()]);
    $source->table('public_campus_redirects')->insert([
        'from_number' => 680002, 'from_slug' => 'campus-rive', 'to_number' => 680001, 'to_slug' => 'campus-centre',
    ]);

    app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    $this->assertDatabaseHas('campus_aliases', ['campus_id' => $centre, 'address_path' => '680002']);
    $this->assertDatabaseHas('campuses', ['id' => $rive, 'signboard_phone' => null]);
    $this->assertDatabaseMissing('campus_cycles', ['campus_id' => $rive]);
});

test('le tarif et la formation restent liés au site et au cycle de l’accord', function () {
    $rive = Campus::factory()->publiee()->create();
    $centre = Campus::factory()->for($rive->institution)->publiee()->create();
    foreach ([$rive, $centre] as $site) {
        CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    }
    $offre = CampusProgram::factory()->for($rive)->create(['duration' => 4, 'duration_unit' => 'mois']);

    refuseParLaBase(fn () => CampusFee::factory()->for($centre)->create(['program_id' => $offre->id]));
    $prix = CampusFee::factory()->for($rive)->create(['program_id' => $offre->id, 'minimum' => 0, 'maximum' => null]);
    expect($prix->texte())->toContain(fcfa('À partir de 0 FCFA'));
    expect($rive->programs()->actifs()->sole()->duration)->toEqual(4);
    $offre->retired_at = now();
    $offre->save();
    expect($rive->fees()->actifs()->count())->toBe(0);
    $this->assertDatabaseCount('campus_fees', 1);
});

test('la date, le destinataire et la valeur de l’accord ne sont pas interchangeables', function () {
    $site = Campus::factory()->publiee()->create();
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    refuseParLaBase(fn () => CampusProgram::factory()->for($site)->create(['application_fee_xaf' => 5000]));
    refuseParLaBase(fn () => CampusFee::factory()->for($site)->create(['confirmed_on' => null]));
    refuseParLaBase(fn () => $site->newQuery()->whereKey($site)->update(['public_phone' => '242000000000']));
});

test('les rubriques respectent le site, ses autorisations et la date locale d’expiration', function () {
    [$source, $centre, $rive, , $formation] = catalogueFictif();
    $jour = $source->scalar("select (current_timestamp at time zone 'Africa/Brazzaville')::date");
    $source->table('campus_programs')->where('id', $formation)->update(['application_fee_confirmed_on' => '2026-09-11']);
    $source->table('education_domains')->where('id', 8)->update(['parent_id' => 10]);
    $source->table('education_domains')->insert(['id' => 10, 'slug' => 'langues-vivantes', 'name' => 'Langues vivantes']);
    $source->table('public_campus_admissions')->insert([
        'campus_id' => $centre, 'school_year' => '2026–2027', 'documents' => '{"Extrait","Photo"}',
        'where_to_apply' => 'Bureau du centre', 'on_site_only' => true, 'declared_on' => '2026-09-10',
        'steps' => '[{"step":"dossier","starts_on":"2026-09-20","label":"Contrôle des pièces","interne":"note privée"}]',
    ]);
    foreach ([$centre, $rive] as $site) {
        $source->table('public_campus_accreditations')->insert([
            'campus_id' => $site, 'program_id' => $formation, 'kind' => 'agrement', 'reference' => 'FICTIF',
            'source_url' => 'javascript:interdit()', 'issued_on' => '2026-08-03',
        ]);
        $source->table('campus_openings')->insert([
            'campus_id' => $site, 'cycle' => 'autre_formation', 'state' => 'disponibles', 'said_on' => $jour, 'expires_on' => $jour,
        ]);
        $source->table('campus_class_sizes')->insert([
            'campus_id' => $site, 'cycle' => 'autre_formation', 'band' => 'moins_de_20', 'said_on' => $jour,
        ]);
    }
    $source->table('campus_openings')->insert([
        'campus_id' => $centre, 'cycle' => 'autre_formation', 'state' => 'complet',
        'said_on' => '2025-01-01', 'expires_on' => '2025-01-31',
    ]);
    $source->table('prive.revision_visible')->insert([
        'campus_id' => $rive, 'statement_body' => 'Non vérifié', 'statement_stated_on' => '2026-08-01',
    ]);
    $source->table('institutions')->update(['facebook_public' => true, 'website_url' => 'https://login:secret@exemple.test']);
    $reprise = app(ReprendreDepuisSupabase::class);
    $bilan = $reprise->handle(true, false, false, fn () => null)->bilan();
    expect($bilan['agrements'])->toMatchArray(['lus' => 2, 'repris' => 1, 'a_part' => 1, 'non_resolus' => 0]);
    $rejeu = $reprise->handle(true, true, false, fn () => null)->bilan();
    foreach (['admissions', 'agrements', 'contacts', 'echeances', 'mots', 'places', 'effectifs', 'equipements'] as $famille) {
        expect($rejeu[$famille])->toMatchArray(['repris' => 0, 'deja_presents' => 1, 'non_resolus' => 0]);
    }

    $site = Campus::query()->with('institution')->findOrFail($centre);
    expect($site->admissions[0]['documents'])->toBe(['Extrait', 'Photo']);
    expect($site->admissions[0]['steps'][0])->toMatchArray(['label' => 'Contrôle des pièces'])->not->toHaveKey('interne');
    expect($site->accreditations[0])->toMatchArray(['program_id' => $formation, 'source_url' => null]);
    expect($site->class_sizes)->toHaveCount(1);
    expect($site->openings)->toHaveCount(1);
    expect($site->openings[0]['expires_on'])->toBe($jour);
    expect($site->contact_deadlines[0]['deadline'])->toBe('2027-01-15');
    expect($site->statement_body)->toBe('Mot fictif de la direction');
    expect($site->institution->website_url)->toBeNull();
    expect($site->institution->facebook_url)->toBe('https://facebook.com/exemple-prive');
    expect($site->institution->facebook_public)->toBeTrue();
    expect($site->programs()->sole()->application_fee_xaf)->toBe(4500);

    $voisin = Campus::query()->findOrFail($rive);
    expect($voisin->openings)->toBe([]);
    expect($voisin->class_sizes)->toBe([]);
    expect($voisin->accreditations)->toBe([]);
    expect($voisin->statement_body)->toBeNull();
    expect($voisin->show_openings_public)->toBeFalse();
    expect($voisin->show_class_sizes_public)->toBeFalse();
});

test('la copie ne publie pas de profil absent de la projection ni un catalogue de domaines circulaire', function (bool $cycle) {
    [$source] = catalogueFictif();
    if ($cycle) {
        $source->table('education_domains')->update(['parent_id' => 8]);
    } else {
        $source->unprepared('alter view public.public_campuses rename to reference_campuses;
            create view public.public_campuses as select * from public.reference_campuses where false');
    }
    [$code] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(1);
    $this->assertDatabaseCount('campuses', 0);
    $this->assertDatabaseCount('import_snapshots', 0);
})->with([true, false]);

test('un autre lot de sites, formations, rubriques et tarifs conserve ses liens et sa visibilité dans la recherche', function () {
    [$source, $centre] = catalogueFictif();
    $nombre = AnalyserLaSource::LOT + 1;
    $source->insert("insert into public.campuses (institution_id, label, publication, public_number, slug)
        select i.id, 'Extension ' || n, 'publiee', 720000 + n, 'extension-' || n
        from public.institutions i cross join generate_series(1, ?::integer) n", [$nombre]);
    $source->insert("insert into public.campus_cycles (campus_id, cycle)
        select id, 'technique' from public.campuses where public_number > 720000");
    $source->insert("insert into public.campus_programs (campus_cycle_id, title, rhythms)
        select id, 'Électricité', '{jour}' from public.campus_cycles where cycle = 'technique'");
    $source->insert("insert into public.campus_fees (campus_id, cycle, minimum, declared_on, confirmed_on)
        select campus_id, 'technique', 9800, '2026-09-11', '2026-09-15' from public.campus_cycles where cycle = 'technique'");
    $source->insert("insert into public.public_campus_posts (campus_id, title, published_on)
        select id, label, '2026-09-13' from public.campuses where public_number > 720000");

    $reprise = app(ReprendreDepuisSupabase::class);
    $reprise->handle(true, false, false, fn () => null);
    $bilan = $reprise->handle(true, true, false, fn () => null)->bilan();
    foreach (['sites' => 2, 'cycles' => 2, 'formations' => 1, 'frais' => 1] as $famille => $initial) {
        expect($bilan[$famille])->toMatchArray(['deja_presents' => $initial + $nombre, 'repris' => 0, 'non_resolus' => 0]);
    }

    $dernier = Campus::query()->where('public_number', 720000 + $nombre)->sole();
    expect($dernier->posts[0]['title'])->toBe($dernier->label);
    expect($dernier->fees()->actifs()->sole()->minimum)->toBe(9800);
    $recherche = app(ChercherSites::class);
    $anglais = new Criteres(['q' => 'anglais', 'domaine' => 'langues', 'rythme' => 'soir', 'frais' => '15000-30000']);
    expect($recherche->requete($anglais)->sole()->id)->toBe($centre);
    expect($recherche->requete(new Criteres(['q' => 'electricite', 'frais' => '0-15000']))->count())->toBe($nombre);

    CampusCycle::query()->where('campus_id', $centre)->update(['retired_at' => now()]);
    expect($recherche->requete($anglais)->exists())->toBeFalse();
    expect($recherche->filtres()['domaine'])->not->toHaveKey('langues');
});

test('une formation ambiguë ou de domaine orphelin et ses frais sont isolés ensemble', function (bool $doublon) {
    [$source, , , $cycle, $formation] = catalogueFictif();
    if ($doublon) {
        $source->table('campus_programs')->insert(['campus_cycle_id' => $cycle, 'title' => ' ANGLAIS DU SOIR ']);
    } else {
        $source->table('campus_programs')->where('id', $formation)->update(['domain_id' => 999]);
    }

    $bilan = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->bilan();
    expect($bilan['formations'])->toMatchArray(['repris' => 0, 'a_part' => $doublon ? 2 : 1, 'non_resolus' => 0]);
    expect($bilan['frais'])->toMatchArray(['repris' => 0, 'a_part' => 1, 'non_resolus' => 0]);
    $this->assertDatabaseCount('campus_programs', 0);
    $this->assertDatabaseCount('campus_fees', 0);
    $this->assertDatabaseHas('import_exceptions', ['family' => 'formations', 'reason' => $doublon ? 'formation_ambigue' : 'domaine_absent']);
})->with([true, false]);
