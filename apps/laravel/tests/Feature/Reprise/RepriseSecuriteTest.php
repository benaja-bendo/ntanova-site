<?php

use App\Actions\Reprise\SourceSupabase;
use App\Enums\RoleEcole;
use App\Exceptions\RepriseImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

beforeEach(fn () => Source::preparer());

/**
 * Une source complète : deux directeurs, un gestionnaire, un relais, un administrateur et un compte Google.
 *
 * @return array<string, string>
 */
function sourceComplete(): array
{
    $source = DB::connection('source');
    $etablissement = Source::etablissement($source, ['name' => 'Complexe Fictif Zêta']);
    $site = Source::site($source, $etablissement, ['label' => 'Site Fictif Zêta', 'publication' => 'publiee']);

    $ids = [
        'directeur' => Source::compte($source, ['email' => 'zeta.directeur@exemple.test'], 'Zoé Directrice-Zêta'),
        'gestionnaire' => Source::compte($source, ['email' => 'zeta.gestionnaire@exemple.test'], 'Zéphyr Gestionnaire-Zêta'),
        'relais' => Source::compte($source, ['email' => 'zeta.relais@exemple.test'], 'Zélie Relais-Zêta'),
        'admin' => Source::compte($source, ['email' => 'zeta.admin@exemple.test'], 'Zacharie Admin-Zêta'),
        'google' => Source::compte($source, ['email' => 'zeta.google@exemple.test', 'encrypted_password' => ''], 'Zita Google-Zêta'),
    ];
    Source::relais($source, $ids['relais']);
    Source::administrateur($source, $ids['admin']);
    Source::mandat($source, $ids['directeur'], $etablissement);
    Source::mandat($source, $ids['gestionnaire'], $etablissement, $site, 'tient_la_page');

    return $ids;
}

/** Les nombres de lignes de toutes les tables que la reprise remplit, plus le journal. */
function etatDeLaCible(): array
{
    return [
        'users' => User::query()->count(),
        'roles' => DB::table('model_has_roles')->count(),
        'institutions' => Institution::query()->withTrashed()->count(),
        'campuses' => Campus::query()->withTrashed()->count(),
        'mandats' => SchoolMembership::query()->count(),
        'journal' => Activity::query()->count(),
    ];
}

test('l\'essai à blanc, par défaut, ne laisse rien dans la cible mais dit ce qui serait repris', function () {
    sourceComplete();
    $niveau = DB::transactionLevel();

    [$code, $sortie] = lancerLaReprise();

    expect($code)->toBe(0)
        // La reprise ouvre sa propre transaction et la referme : celle du test reste intacte.
        ->and(DB::transactionLevel())->toBe($niveau)
        ->and(etatDeLaCible())->toBe(['users' => 0, 'roles' => 0, 'institutions' => 0, 'campuses' => 0, 'mandats' => 0, 'journal' => 0])
        ->and($sortie)->toContain('ESSAI À BLANC')->toContain('rien n’a été écrit')
        ->and($sortie)->toMatch('/repris\s+4/')
        ->and($sortie)->toContain('compte : sans_mot_de_passe');
});

test('--ecrire reprend tout, et une seule entrée de journal ne porte que des nombres', function () {
    sourceComplete();
    $niveau = DB::transactionLevel();

    [$code] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(0)
        ->and(DB::transactionLevel())->toBe($niveau)
        ->and(etatDeLaCible())->toBe(['users' => 4, 'roles' => 2, 'institutions' => 1, 'campuses' => 1, 'mandats' => 2, 'journal' => 1]);

    $entree = Activity::query()->sole();
    expect($entree->log_name)->toBe('reprise')
        ->and($entree->causer_id)->toBeNull()
        ->and($entree->subject_id)->toBeNull()
        ->and($entree->properties['par'])->toBe('console')
        ->and($entree->properties['nombres']['comptes.repris'])->toBe(4);

    $contenu = json_encode($entree->properties);
    expect($contenu)->not->toContain('exemple.test')->not->toContain('Zêta');
});

test('la reprise est une seule transaction : une erreur d\'écriture en cours de route ne laisse rien', function () {
    sourceComplete();
    // Les mandats s'écrivent en dernier : après les comptes, les rôles, les établissements et les sites.
    DB::unprepared(<<<'SQL'
        create function refuser_les_mandats() returns trigger language plpgsql as $$
        begin raise exception 'adresse-secrete-du-message'; end; $$;
        create trigger refuser_les_mandats before insert on school_memberships for each row execute function refuser_les_mandats();
        SQL);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(1)
        ->and(etatDeLaCible())->toBe(['users' => 0, 'roles' => 0, 'institutions' => 0, 'campuses' => 0, 'mandats' => 0, 'journal' => 0])
        ->and($sortie)->toContain('rien n’est écrit')
        // Le message d'une erreur SQL peut citer une valeur : seul le code sort.
        ->and($sortie)->not->toContain('adresse-secrete-du-message');
});

test('--ecrire refuse de partir si une table cible n\'est pas vide, essai à blanc compris', function () {
    sourceComplete();
    User::factory()->create();

    foreach ([[], ['--ecrire' => true]] as $options) {
        [$code, $sortie] = lancerLaReprise($options);

        expect($code)->toBe(1)
            ->and($sortie)->toContain('users')->toContain('--reprendre')
            ->and(User::query()->count())->toBe(1);
    }
});

test('--reprendre refuse de transférer des mandats sur un UUID préexistant sans preuve de reprise', function () {
    $ids = sourceComplete();
    $existant = User::factory()->create(['id' => $ids['directeur'], 'name' => 'Nom de la cible', 'email' => 'cible@exemple.test']);
    $avant = DB::table('users')->where('id', $existant->id)->first();

    [$code] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);

    expect($code)->toBe(1)
        ->and(DB::table('users')->where('id', $existant->id)->first())->toEqual($avant)
        ->and(User::query()->count())->toBe(1)
        ->and(DB::table('model_has_roles')->count())->toBe(0)
        ->and(SchoolMembership::query()->count())->toBe(0);
});

test('rejouer --ecrire --reprendre ne crée aucun doublon et n\'écrit plus rien', function () {
    sourceComplete();

    lancerLaReprise(['--ecrire' => true]);
    $apres = etatDeLaCible();
    $mandats = SchoolMembership::query()->orderBy('id')->get()->toArray();

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);

    expect($code)->toBe(0)
        ->and(array_diff_key(etatDeLaCible(), ['journal' => 0]))->toBe(array_diff_key($apres, ['journal' => 0]))
        ->and(SchoolMembership::query()->orderBy('id')->get()->toArray())->toBe($mandats)
        ->and($sortie)->toMatch('/déjà présents dans la cible \(laissés tels quels\)\s+4/');
});

test('--reprendre refuse un compte dont l\'adresse appartient déjà à un autre compte de la cible', function () {
    $ids = sourceComplete();
    User::factory()->create(['email' => 'zeta.directeur@exemple.test']);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);

    expect($code)->toBe(1)
        ->and($sortie)->toContain($ids['directeur'])
        ->and($sortie)->not->toContain('exemple.test')
        ->and(User::query()->count())->toBe(1);
});

test('une source non locale est refusée sans --source-distante', function () {
    sourceComplete();
    config(['database.connections.source.host' => 'base.exemple.test']);
    DB::purge('source');

    [$code, $sortie] = lancerLaReprise();

    expect($code)->toBe(1)->and($sortie)->toContain('pas locale')->toContain('--source-distante');
});

test('les hôtes locaux passent, le reste demande --source-distante', function (string $hote, bool $local) {
    config(['database.connections.source.host' => $hote]);
    DB::purge('source');
    $source = app(SourceSupabase::class);

    expect($source->estLocale($source->connexion()))->toBe($local);

    if ($local) {
        $source->verifier(false);
    } else {
        expect(fn () => $source->verifier(false))->toThrow(RepriseImpossible::class);
        $source->verifier(true);
    }
})->with([
    'ipv4' => ['127.0.0.1', true],
    'nom local' => ['localhost', true],
    'ipv6' => ['::1', true],
    'socket' => ['/tmp', true],
    'machine du réseau' => ['192.168.1.20', false],
    'hôte en ligne' => ['db.exemple.test', false],
    'préfixe trompeur' => ['127.0.0.1.exemple.test', false],
]);

test('sans REPRISE_SOURCE_URL la commande refuse de partir', function () {
    config(['database.connections.source' => [...config('database.connections.source'), 'host' => null, 'database' => null]]);
    DB::purge('source');

    [$code, $sortie] = lancerLaReprise();

    expect($code)->toBe(1)->and($sortie)->toContain('REPRISE_SOURCE_URL');
});

test('une source qui est la base de l\'application elle-même est refusée', function () {
    config(['database.connections.source' => config('database.connections.pgsql')]);
    DB::purge('source');

    [$code, $sortie] = lancerLaReprise();

    expect($code)->toBe(1)->and($sortie)->toContain('base de l’application');
});

test('une base qui n\'est pas une copie de Supabase est refusée avec un message clair', function () {
    DB::connection('source')->unprepared('drop table public.relais');

    [$code, $sortie] = lancerLaReprise();

    expect($code)->toBe(1)->and($sortie)->toContain('schéma attendu');
});

test('la source est lue dans une transaction en lecture seule : toute écriture est refusée par PostgreSQL', function () {
    sourceComplete();
    $source = app(SourceSupabase::class);

    $lecture = $source->lire(fn ($connexion) => $connexion->scalar('show transaction_read_only'));
    expect($lecture)->toBe('on');

    foreach ([
        fn ($c) => $c->table('public.profiles')->insert(['id' => (string) Str::uuid()]),
        fn ($c) => $c->table('auth.users')->update(['encrypted_password' => 'x']),
        fn ($c) => $c->unprepared('truncate prive.admins'),
        fn ($c) => $c->unprepared('create table public.intrus (id int)'),
    ] as $ecriture) {
        try {
            $source->lire($ecriture);
            $refuse = false;
        } catch (QueryException $erreur) {
            $refuse = $erreur->getPrevious()?->getCode() === '25006';
        }

        expect($refuse)->toBeTrue('PostgreSQL aurait dû refuser (25006, lecture seule).');
    }
});

test('la source n\'est jamais modifiée, ni par l\'essai à blanc, ni par la reprise, ni par un refus', function () {
    sourceComplete();
    $source = DB::connection('source');
    $avant = Source::instantane($source);

    lancerLaReprise();
    lancerLaReprise(['--ecrire' => true]);
    lancerLaReprise(['--ecrire' => true]);
    lancerLaReprise(['--ecrire' => true, '--reprendre' => true]);

    expect(Source::instantane($source))->toBe($avant)
        ->and($avant)->not->toBe('');
});

test('aucun affichage de la reprise ne contient d\'adresse, de nom, ni de mot de passe', function () {
    sourceComplete();
    $source = DB::connection('source');
    $source->unprepared('alter table public.school_memberships drop constraint school_memberships_check, drop constraint school_memberships_check2, drop constraint school_memberships_check1');
    // Un mandat refusé, pour que le rapport porte des anomalies.
    Source::mandat($source, Source::compte($source, ['email' => 'zeta.google2@exemple.test', 'encrypted_password' => ''], 'Zorro Google-Zêta'), Source::etablissement($source, ['name' => 'Établissement Zêta Deux']));

    $sorties = [
        lancerLaReprise()[1],
        lancerLaReprise(['--ecrire' => true, '-v' => true])[1],
        lancerLaReprise(['--ecrire' => true, '--reprendre' => true, '-v' => true])[1],
        lancerLaReprise(['--ecrire' => true])[1],
    ];

    foreach ($sorties as $sortie) {
        expect($sortie)->not->toContain('exemple.test')->not->toContain('Zêta')->not->toContain('$2')->not->toContain('@');
    }
});

test('aucune notification ni aucun e-mail ne part vers les personnes reprises', function () {
    Notification::fake();
    Mail::fake();
    sourceComplete();

    lancerLaReprise(['--ecrire' => true]);

    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

test('une nouvelle copie avec un retrait interrompt la reprise avant toute écriture', function () {
    $ids = sourceComplete();
    lancerLaReprise(['--ecrire' => true]);
    $avant = etatDeLaCible();
    $source = DB::connection('source');
    $source->table('public.school_memberships')->where('account_id', $ids['directeur'])
        ->update(['status' => 'retire', 'revoked_at' => now()]);
    Source::compte($source);

    [$code, $sortie] = lancerLaReprise(['--reprendre' => true, '--ecrire' => true]);

    expect($code)->toBe(1);
    expect($sortie)->toContain('source a changé')->not->toContain('@');
    expect(etatDeLaCible())->toBe($avant);
});

test('la preuve Google vérifiée conserve le même compte mixte et ses mandats sans lui donner la direction', function () {
    $source = DB::connection('source');
    $id = Source::compte($source, ['encrypted_password' => null, 'email' => 'mixte@example.test']);
    Source::administrateur($source, $id);
    Source::relais($source, $id);
    $source->table('auth.identities')->insert([
        'provider_id' => 'sujet-fictif',
        'user_id' => $id,
        'provider' => 'google',
        'identity_data' => json_encode(['sub' => 'sujet-fictif', 'email' => 'mixte@example.test', 'email_verified' => true]),
    ]);
    $ecole = Source::etablissement($source);
    $site = Source::site($source, $ecole);
    Source::mandat($source, $id, $ecole);
    Source::mandat($source, $id, $ecole, $site, 'tient_la_page', 'actif', ['can_authorize_public_phone' => true]);
    $avant = Source::instantane($source);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(0);
    $user = User::findOrFail($id);
    expect($user->password)->toBeNull();
    expect($user->google_subject)->toBe('sujet-fictif');
    expect($user->hasAllRoles(['administrateur', 'relais']))->toBeTrue();
    expect($user->can('propose', Campus::findOrFail($site)))->toBeTrue();
    expect($user->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, Campus::findOrFail($site)]))->toBeFalse();
    expect($user->schoolMemberships()->where('can_authorize_public_phone', true)->count())->toBe(2);
    expect($sortie)->not->toContain('mixte@', 'sujet-fictif');
    expect(Source::instantane($source))->toBe($avant);
});

test('le responsable historique ne nomme personne, même pour son établissement', function () {
    $ids = sourceComplete();
    lancerLaReprise(['--ecrire' => true]);
    $user = User::findOrFail($ids['directeur']);
    $site = Campus::sole();
    expect($user->can('propose', $site->institution))->toBeTrue();
    expect($user->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, $site]))->toBeFalse();
});

test('une adresse commune, un sujet incohérent ou une confirmation manquante laissent le compte Google en attente', function (array $modifications) {
    $source = DB::connection('source');
    $id = Source::compte($source, ['encrypted_password' => null, 'email' => 'contact@example.test']);
    $source->table('auth.identities')->insert([
        'provider_id' => 'sujet-fictif',
        'user_id' => $id,
        'provider' => 'google',
        'identity_data' => json_encode([...['sub' => 'sujet-fictif', 'email' => 'contact@example.test', 'email_verified' => true], ...$modifications]),
    ]);
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(0);
    $this->assertDatabaseCount('users', 0);
    expect($sortie)->toContain('Google en attente', $id, 'avant --ecrire')->not->toContain('@', 'sujet-fictif');
})->with([
    'autre sujet' => [['sub' => 'second']],
    'autre adresse' => [['email' => 'autre@example.test']],
    'non vérifié' => [['email_verified' => false]],
    'mauvais type' => [['email_verified' => 'true']],
]);
