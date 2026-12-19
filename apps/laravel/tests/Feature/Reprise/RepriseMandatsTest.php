<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

test('le catalogue reprend aussi l’établissement sans mandat', function () {
    $jeu = sourceAvecMandats();

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    expect(Institution::query()->count())->toBe(2)
        ->and(Institution::query()->where('name', 'Établissement Sans Mandat')->exists())->toBeTrue()
        ->and(Campus::query()->count())->toBe(2)
        ->and($rapport)->toMatchArray(['etablissements.repris' => 2, 'sites.repris' => 2]);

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

    // Deux mandats ouverts identiques ne donnent aucun droit avant arbitrage.
    $repris = SchoolMembership::query()->pluck('id')->all();
    expect($repris)->toBeEmpty();
    expect(DB::table('import_exceptions')->where('family', 'mandats')->count())->toBe(2);

    $anomalies = $rapport->anomalies();
    $comptes = $rapport->nombres();

    expect($comptes['ignore.mandat.compte_non_repris'])->toBe(2)
        ->and($comptes['ignore.mandat.etablissement_absent_ou_non_reprenable'])->toBe(1)
        ->and($comptes['ignore.mandat.site_hors_etablissement'])->toBe(1)
        ->and($comptes['ignore.mandat.site_absent_ou_non_reprenable'])->toBe(1)
        ->and($comptes['ignore.mandat.gestionnaire_sans_site'])->toBe(1)
        ->and($comptes['ignore.mandat.retrait_incoherent'])->toBe(1)
        ->and($comptes['ignore.mandat.doublon_ouvert'])->toBe(2)
        ->and($comptes['mandats.lus'])->toBe(9)
        ->and($comptes['mandats.repris'])->toBe(0);

    expect($anomalies['mandats non repris : compte_non_repris'])->toContain($refus['compte_non_repris'], $refus['compte_supprime'])
        ->and([...$repris, ...$anomalies['mandats non repris : doublon_ouvert']])->toEqualCanonicalizing([$bon, $refus['doublon_ouvert']])
        ->and($anomalies['mandats non repris : gestionnaire_sans_site'])->toBe([$refus['gestionnaire_sans_site']])
        ->and($anomalies['mandats non repris : retrait_incoherent'])->toBe([$refus['retrait_incoherent']]);

    // Seuls le fantôme et le site incohérent restent absents. Aucune attribution au mauvais site.
    expect(Institution::query()->pluck('id')->all())->toEqualCanonicalizing([$etablissement, $autreEtablissement])
        ->and(Campus::query()->pluck('id')->all())->toEqualCanonicalizing([$siteBon, $siteAutre]);
});

test('le rejet du mandat ne fait pas perdre l’établissement', function () {
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source);
    $google = Source::compte($source, ['email' => 'seul@exemple.test', 'encrypted_password' => ''], 'Seul Fictif');
    Source::mandat($source, $google, $etablissement);

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    expect(Institution::query()->sole()->id)->toBe($etablissement)
        ->and(SchoolMembership::query()->count())->toBe(0)
        ->and($rapport['ignore.mandat.compte_non_repris'])->toBe(1);
});

test('le responsable repris garde ses gestes de page sans en gagner aucun, et la perte du droit sur les frais est signalée', function () {
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source);
    $site = Source::site($source, $etablissement, ['publication' => 'publiee']);
    $mandat = fn (?string $lieu, string $role = 'responsable', string $statut = 'actif', array $surcharge = []): string => Source::mandat($source, Source::compte($source), $etablissement, $lieu, $role, $statut, $surcharge);
    $deLEcole = $mandat(null);
    $duSite = $mandat($site);
    $suspendu = $mandat($site, statut: 'suspendu');
    $delegue = $mandat($site, 'tient_la_page', surcharge: ['can_authorize_fees' => true]);
    $mandat($site, 'tient_la_page');
    $mandat($site, statut: 'retire');

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    // Sans les essais scolaires ouverts, les gestes de dossier seraient refusés pour une autre raison.
    activerEssaiScolaire('archives', 'professeur', 'famille');
    $gestes = function (string $id): array {
        $repris = SchoolMembership::query()->findOrFail($id);

        return array_values(array_filter(PermissionEcole::cases(), fn (PermissionEcole $geste) => $geste !== PermissionEcole::ProposerCommun
            && SchoolMembership::query()->autorise($repris->user, $geste, $repris)->exists()));
    };
    $commun = fn (string $id): bool => Gate::forUser(SchoolMembership::query()->findOrFail($id)->user)->allows('propose', Institution::findOrFail($etablissement));
    $attendus = [PermissionEcole::ConsulterPage, PermissionEcole::ProposerSite, PermissionEcole::AutoriserTelephone];

    expect($gestes($deLEcole))->toBe($attendus)
        ->and($gestes($duSite))->toBe($attendus)
        ->and($commun($deLEcole))->toBeTrue()
        ->and($commun($duSite))->toBeFalse()
        ->and($rapport->nombres()['mandats.frais_non_repris'])->toBe(4)
        ->and($rapport->anomalies()['droit sur les frais non repris (réservé à la direction)'])->toEqualCanonicalizing([$deLEcole, $duSite, $suspendu, $delegue]);
});

test('une copie d\'avant le droit sur les frais se reprend toujours', function () {
    $ids = sourceAvecMandats();
    DB::connection('source')->unprepared('alter table public.school_memberships drop column can_authorize_fees; alter table public.campuses drop column trashed_at');

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    // Seul le responsable avait ce droit : la délégation n'existait pas encore.
    expect($rapport->anomalies()['droit sur les frais non repris (réservé à la direction)'])->toBe([$ids['mandats']['directeur']]);
});

test('un site à la corbeille y reste, et un site prêt mais pas encore publié garde son mandat', function () {
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source);
    $corbeille = Source::site($source, $etablissement, ['publication' => 'retiree', 'retired_at' => '2026-06-01 00:00:00+00', 'trashed_at' => '2026-06-02 00:00:00+00']);
    $pret = Source::site($source, $etablissement, ['publication' => 'prete']);
    $compte = Source::compte($source);
    $surCorbeille = Source::mandat($source, $compte, $etablissement, $corbeille, 'tient_la_page');
    $surPret = Source::mandat($source, $compte, $etablissement, $pret, 'tient_la_page');

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);
    $personne = User::findOrFail($compte);
    $efface = Campus::query()->withTrashed()->findOrFail($corbeille);

    expect($efface->deleted_at?->toDateTimeString())->toBe('2026-06-02 00:00:00')
        ->and($personne->can('propose', $efface))->toBeFalse()
        ->and(Campus::query()->findOrFail($pret)->publication->value)->toBe('brouillon')
        ->and($personne->can('propose', Campus::query()->findOrFail($pret)))->toBeTrue()
        ->and(SchoolMembership::query()->pluck('id')->all())->toEqualCanonicalizing([$surCorbeille, $surPret])
        ->and($rapport->anomalies()['site à la corbeille à la source, repris à la corbeille'])->toBe([$corbeille])
        ->and($rapport->nombres()['sites.prets_en_brouillon'])->toBe(1);
});
