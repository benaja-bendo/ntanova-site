<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

beforeEach(fn () => Source::preparer());

/**
 * @return array{directeur: string, gestionnaire: string, etablissement: string, site: string, mandats: array<string, string>}
 */
function sourceAvecMandats(): array
{
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source, ['name' => 'Complexe Fictif Alpha', 'kind' => 'confessionnelle']);
    $source->table('campus_public_numbers')->insert([['number' => 562818], ['number' => 610986]]);
    $site = Source::site($source, $etablissement, ['label' => 'Site Fictif Nord', 'publication' => 'publiee', 'public_number' => 562818, 'slug' => 'fictif', 'shifts' => '{matin,soir}']);
    $autreSite = Source::site($source, $etablissement, ['label' => 'Site Fictif Sud', 'publication' => 'retiree', 'retired_at' => '2026-06-01 00:00:00+00']);
    Source::etablissement($source, ['name' => 'Établissement Sans Mandat']);

    $directeur = Source::compte($source, ['email' => 'directeur@exemple.test'], 'Dominique Directrice');
    $gestionnaire = Source::compte($source, ['email' => 'gestionnaire@exemple.test'], 'Gaspard Gestionnaire');

    return [
        'directeur' => $directeur,
        'gestionnaire' => $gestionnaire,
        'etablissement' => $etablissement,
        'site' => $site,
        'mandats' => [
            'directeur' => Source::mandat($source, $directeur, $etablissement),
            'gestionnaire' => Source::mandat($source, $gestionnaire, $etablissement, $site, 'tient_la_page'),
            'suspendu' => Source::mandat($source, $directeur, $etablissement, $site, 'tient_la_page', 'suspendu'),
            'retire' => Source::mandat($source, $gestionnaire, $etablissement, $autreSite, 'tient_la_page', 'retire'),
        ],
    ];
}

test('les mandats sont repris avec leurs rôles, leurs statuts et leurs dates, sans celui qui les a accordés', function () {
    $jeu = sourceAvecMandats();

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    $directeur = SchoolMembership::query()->findOrFail($jeu['mandats']['directeur']);
    expect($directeur->role)->toBe(RoleEcole::ResponsableDePage)
        ->and($directeur->status)->toBe(StatutMandat::Actif)
        ->and($directeur->user_id)->toBe($jeu['directeur'])
        ->and($directeur->institution_id)->toBe($jeu['etablissement'])
        ->and($directeur->campus_id)->toBeNull()
        ->and($directeur->granted_by)->toBeNull()
        ->and($directeur->granted_at->toDateTimeString())->toBe('2026-04-01 09:00:00')
        ->and($directeur->status_changed_at->toDateTimeString())->toBe('2026-05-01 09:00:00')
        ->and($directeur->revoked_at)->toBeNull();

    $gestionnaire = SchoolMembership::query()->findOrFail($jeu['mandats']['gestionnaire']);
    expect($gestionnaire->role)->toBe(RoleEcole::GestionnaireDePage)
        ->and($gestionnaire->campus_id)->toBe($jeu['site']);

    expect(SchoolMembership::query()->findOrFail($jeu['mandats']['suspendu'])->status)->toBe(StatutMandat::Suspendu);

    $retire = SchoolMembership::query()->findOrFail($jeu['mandats']['retire']);
    expect($retire->status)->toBe(StatutMandat::Retire)
        ->and($retire->revoked_at?->toDateTimeString())->toBe('2026-05-01 09:00:00');

    expect($rapport)->toMatchArray([
        'mandats.lus' => 4,
        'mandats.repris' => 4,
        'mandats.actif' => 2,
        'mandats.suspendu' => 1,
        'mandats.retire' => 1,
    ]);
});

test('seuls les établissements et les sites cités par un mandat repris sont repris, avec leurs colonnes minimales', function () {
    $jeu = sourceAvecMandats();

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    expect(Institution::query()->count())->toBe(1)
        ->and(Campus::query()->count())->toBe(2)
        ->and($rapport)->toMatchArray(['etablissements.repris' => 1, 'sites.repris' => 2]);

    $etablissement = Institution::query()->findOrFail($jeu['etablissement']);
    expect(Campus::where('publication', 'retiree')->sole()->private_status)->toBe('a_verifier');
    expect($etablissement->name)->toBe('Complexe Fictif Alpha')
        ->and($etablissement->kind)->toBe('confessionnelle');

    $site = Campus::query()->findOrFail($jeu['site']);
    $this->get('/ecoles/fictif-562818/')->assertOk()->assertSee('Le matin · Le soir');
    expect(DB::table('campus_public_numbers')->count())->toBe(2);
    expect($site->label)->toBe('Site Fictif Nord')
        ->and($site->institution_id)->toBe($jeu['etablissement'])
        ->and($site->deleted_at)->toBeNull();
});

test('un mandat qui ne se tient pas n\'est pas forcé : compté par motif et signalé par son identifiant', function () {
    $source = DB::connection('source');
    // Les contraintes de la source empêchent ces données : on les retire pour fabriquer ce qu'une vieille copie pourrait contenir.
    $source->unprepared('alter table public.school_memberships drop constraint school_memberships_check, drop constraint school_memberships_check2, drop constraint school_memberships_check1');
    $source->unprepared('drop index public.school_memberships_un_seul_ouvert');

    $etablissement = Source::etablissement($source);
    $autreEtablissement = Source::etablissement($source);
    $siteAutre = Source::site($source, $autreEtablissement, ['publication' => 'publiee']);
    $siteRetireSansDate = Source::site($source, $etablissement, ['publication' => 'retiree']);
    $siteBon = Source::site($source, $etablissement, ['publication' => 'publiee']);
    $compte = Source::compte($source, ['email' => 'mandats@exemple.test'], 'Mandats Fictifs');
    $google = Source::compte($source, ['email' => 'g@exemple.test', 'encrypted_password' => ''], 'Google Fictif');
    $fantome = (string) Str::uuid();
    $profilFantome = Source::compte($source, ['email' => 'fantome@exemple.test', 'deleted_at' => '2026-06-01 00:00:00+00'], 'Fantôme Fictif');

    $bon = Source::mandat($source, $compte, $etablissement);
    $refus = [
        'compte_non_repris' => Source::mandat($source, $google, $etablissement),
        'compte_supprime' => Source::mandat($source, $profilFantome, $etablissement),
        'etablissement_absent_ou_non_reprenable' => Source::mandat($source, $compte, $fantome),
        'site_hors_etablissement' => Source::mandat($source, $compte, $etablissement, $siteAutre, 'tient_la_page'),
        'site_absent_ou_non_reprenable' => Source::mandat($source, $compte, $etablissement, $siteRetireSansDate, 'tient_la_page'),
        'gestionnaire_sans_site' => Source::mandat($source, $compte, $etablissement, null, 'tient_la_page', 'suspendu'),
        'retrait_incoherent' => Source::mandat($source, $compte, $etablissement, $siteBon, 'responsable', 'retire', ['revoked_at' => null]),
        'doublon_ouvert' => Source::mandat($source, $compte, $etablissement),
    ];

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    // Deux mandats ouverts identiques : le premier par identifiant est repris, l'autre est signalé (lequel dépend des identifiants).
    $repris = SchoolMembership::query()->pluck('id')->all();
    expect($repris)->toHaveCount(1)->and($repris[0])->toBeIn([$bon, $refus['doublon_ouvert']]);

    $anomalies = $rapport->anomalies();
    $comptes = $rapport->nombres();

    expect($comptes['ignore.mandat.compte_non_repris'])->toBe(2)
        ->and($comptes['ignore.mandat.etablissement_absent_ou_non_reprenable'])->toBe(1)
        ->and($comptes['ignore.mandat.site_hors_etablissement'])->toBe(1)
        ->and($comptes['ignore.mandat.site_absent_ou_non_reprenable'])->toBe(1)
        ->and($comptes['ignore.mandat.gestionnaire_sans_site'])->toBe(1)
        ->and($comptes['ignore.mandat.retrait_incoherent'])->toBe(1)
        ->and($comptes['ignore.mandat.doublon_ouvert'])->toBe(1)
        ->and($comptes['mandats.lus'])->toBe(9)
        ->and($comptes['mandats.repris'])->toBe(1);

    expect($anomalies['mandats non repris : compte_non_repris'])->toContain($refus['compte_non_repris'], $refus['compte_supprime'])
        ->and([...$repris, ...$anomalies['mandats non repris : doublon_ouvert']])->toEqualCanonicalizing([$bon, $refus['doublon_ouvert']])
        ->and($anomalies['mandats non repris : gestionnaire_sans_site'])->toBe([$refus['gestionnaire_sans_site']])
        ->and($anomalies['mandats non repris : retrait_incoherent'])->toBe([$refus['retrait_incoherent']]);

    // Rien de ce que ces mandats citaient seul n'est repris : ni l'établissement fantôme, ni le site d'un autre établissement.
    expect(Institution::query()->pluck('id')->all())->toBe([$etablissement])
        ->and(Campus::query()->count())->toBe(0);
});

test('un établissement cité seulement par un mandat refusé n\'est pas repris', function () {
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source);
    $google = Source::compte($source, ['email' => 'seul@exemple.test', 'encrypted_password' => ''], 'Seul Fictif');
    Source::mandat($source, $google, $etablissement);

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    expect(Institution::query()->count())->toBe(0)
        ->and(SchoolMembership::query()->count())->toBe(0)
        ->and($rapport['ignore.mandat.compte_non_repris'])->toBe(1);
});
