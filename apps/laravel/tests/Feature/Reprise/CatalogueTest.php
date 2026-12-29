<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Exceptions\RepriseImpossible;
use App\Models\Campus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

beforeEach(fn () => Source::preparer());

test('homonymes, second site, position et relevé survivent à deux passages sans ouvrir de mandat', function () {
    $source = DB::connection('source');
    $parent = null;
    foreach (['country', 'department', 'city', 'arrondissement', 'quarter'] as $niveau => $genre) {
        $division = (string) Str::uuid();
        $source->table('geo_divisions')->insert([
            'id' => $division, 'parent_id' => $parent, 'level' => $niveau, 'name' => 'Zone '.$niveau,
            'country_code' => 'CG', 'kind' => $genre, 'path' => 'cg.zone_'.$niveau, 'slug' => 'zone-'.$niveau,
        ]);
        $parent = $division;
    }
    $relais = Source::compte($source);
    Source::relais($source, $relais, 'suspendu');
    $a = Source::etablissement($source, ['name' => 'Collège Témoin']);
    $b = Source::etablissement($source, ['name' => 'Collège Témoin']);
    $second = null;
    foreach ([610001 => $a, 610002 => $a, 610003 => $b] as $numero => $ecole) {
        $source->table('campus_public_numbers')->insert(['number' => $numero]);
        $id = Source::site($source, $ecole, [
            'publication' => 'publiee', 'public_number' => $numero, 'slug' => 'temoin',
            'division_id' => $division, 'position' => '(11.88944,-4.8812)', 'position_source' => 'relais',
            'neighbourhood' => 'Jardins fictifs', 'origin' => 'field', 'landmark' => 'Place des essais',
            'surveyed_at' => '2026-10-10 12:00:00+00',
        ]);
        if ($numero === 610002) {
            $second = $id;
        }
        $source->table('public_campus_address_resolutions')->insert([
            'address_path' => $numero === 610002 ? 'cg/zone/second' : 'cg/zone/temoin',
            'kind' => 'geographique', 'lookup_slug' => 'temoin', 'target_number' => $numero, 'target_slug' => 'temoin',
        ]);
    }

    $releve = (string) Str::uuid();
    $source->table('field_submissions')->insert([
        'id' => $releve, 'relay_id' => $relais, 'campus_id' => $second, 'status' => 'accepte',
        'position' => '(11.88945,-4.8813)', 'accuracy_m' => 6.5, 'sign_name' => 'Autre nom observé',
        'payable' => false, // Ce témoin de catalogue ne porte aucune décision de rémunération.
        'levels' => '{primaire}', 'taken_at' => '2026-10-10 12:00:00+00',
    ]);
    $avant = Source::instantane($source);
    $action = app(ReprendreDepuisSupabase::class);
    $action->handle(true, false, false, fn () => null);
    $bilan = $action->handle(true, true, false, fn () => null)->bilan();
    expect(Source::instantane($source))->toBe($avant)
        ->and($bilan['adresses'])->toMatchArray(['lus' => 3, 'deja_presents' => 1, 'a_part' => 2])
        ->and($bilan['sites'])->toMatchArray(['lus' => 3, 'repris' => 0, 'deja_presents' => 3, 'non_resolus' => 0])
        ->and(DB::table('campus_aliases')->sole()->campus_id)->toBe($second)
        ->and(DB::table('import_exceptions')->where('family', 'adresses')->count())->toBe(2)
        ->and(DB::table('school_memberships')->count())->toBe(0);
    $this->assertDatabaseCount('institutions', 2);
    $this->assertDatabaseHas('campuses', [
        'id' => $second, 'institution_id' => $a, 'division_id' => $division, 'longitude' => 11.88944,
        'latitude' => -4.8812, 'city' => 'Zone 2', 'district' => 'Zone 3', 'position_source' => 'relais',
        'origin' => 'field', 'neighbourhood' => 'Jardins fictifs', 'landmark' => 'Place des essais',
    ]);
    $this->assertDatabaseHas('field_submissions', [
        'id' => $releve, 'relay_id' => $relais, 'campus_id' => $second, 'status' => 'accepte',
        'sign_name' => 'Autre nom observé', 'longitude' => 11.88945, 'latitude' => -4.8813, 'accuracy_m' => 6.5,
    ]);
    expect(DB::table('field_submissions')->value('payload->levels'))->toBe('["primaire"]');
});

test('la comparaison détecte une altération ou une ligne en trop avant validation', function (string $effet) {
    $source = DB::connection('source');
    Source::site($source, Source::etablissement($source));
    DB::unprepared("create function simuler_ecart() returns trigger language plpgsql as $$ begin $effet return new; end $$;
        create trigger ecart before insert on campuses for each row execute function simuler_ecart()");
    expect(fn () => app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null))
        ->toThrow(RepriseImpossible::class, 'Écart');
    expect(Campus::query()->count())->toBe(0);
    $this->assertDatabaseCount('import_snapshots', 0);
})->with(["new.label := 'Écart';", "insert into institutions (id, name) values (gen_random_uuid(), 'Intrus');"]);

test('un rejeu ne rétablit jamais un mandat retiré de la cible', function () {
    $source = DB::connection('source');
    $id = Source::mandat($source, Source::compte($source), Source::etablissement($source));
    $action = app(ReprendreDepuisSupabase::class);
    $action->handle(true, false, false, fn () => null);
    DB::table('school_memberships')->where('id', $id)->delete();
    expect(fn () => $action->handle(true, true, false, fn () => null))->toThrow(RepriseImpossible::class, 'Écart');
    $this->assertDatabaseCount('school_memberships', 0);
});

test('les accords Astro restent distincts par site et ne confirment pas une édition Laravel', function () {
    $source = DB::connection('source');
    $ecole = Source::etablissement($source);
    $direction = Source::site($source, $ecole, [
        'verification_state' => 'verifiee', 'verified_on' => '2026-10-10', 'verified_role' => 'directeur',
    ]);
    $declaration = Source::site($source, $ecole, [
        'origin' => 'school', 'school_declared_on' => '2026-10-11', 'public_phone_agreed_on' => '2026-10-12',
    ]);
    foreach ([false, true] as $reprise) {
        app(ReprendreDepuisSupabase::class)->handle(true, $reprise, false, fn () => null);
    }
    $this->assertDatabaseHas('campuses', [
        'id' => $direction, 'astro_verification_state' => 'verifiee', 'astro_verified_on' => '2026-10-10',
        'astro_verified_role' => 'directeur', 'astro_school_declared_on' => null,
    ]);
    $this->assertDatabaseHas('campuses', [
        'id' => $declaration, 'astro_verification_state' => 'relevee', 'astro_verified_on' => null,
        'astro_school_declared_on' => '2026-10-11', 'astro_public_phone_agreed_on' => '2026-10-12',
    ]);
    $this->assertDatabaseCount('page_confirmations', 0);
    expect(Campus::findOrFail($direction)->toArray())->not->toHaveKey('astro_verified_role');
});

test('des coordonnées GPS à 15 chiffres significatifs passent l’écriture et le rapprochement sans tronquage', function () {
    $source = DB::connection('source');
    $relais = Source::compte($source);
    $ecole = Source::etablissement($source);
    $site = Source::site($source, $ecole, [
        'position' => '(11.9017360855372,-4.75291030793791)',
    ]);
    $releve = (string) Str::uuid();
    $source->table('field_submissions')->insert([
        'id' => $releve, 'relay_id' => $relais, 'campus_id' => $site, 'status' => 'accepte', 'payable' => false,
        'position' => '(11.8951578309528,-4.76152387879303)', 'accuracy_m' => 4.25, 'sign_name' => 'GPS Précis',
        'levels' => '{primaire}', 'taken_at' => '2026-10-10 12:00:00+00',
    ]);

    $action = app(ReprendreDepuisSupabase::class);
    $action->handle(true, false, false, fn () => null);
    $action->handle(true, true, false, fn () => null);

    expect(DB::table('campuses')->where('id', $site)->value('longitude'))->toBe(11.9017360855372)
        ->and(DB::table('campuses')->where('id', $site)->value('latitude'))->toBe(-4.75291030793791)
        ->and(DB::table('field_submissions')->where('id', $releve)->value('longitude'))->toBe(11.8951578309528)
        ->and(DB::table('field_submissions')->where('id', $releve)->value('latitude'))->toBe(-4.76152387879303);
});
