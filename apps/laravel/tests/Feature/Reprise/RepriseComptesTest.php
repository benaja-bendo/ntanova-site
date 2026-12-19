<?php

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Enums\Role;
use App\Models\RelayApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

beforeEach(fn () => Source::preparer());

/**
 * Une source variée : de quoi reprendre, et un compte de chaque catégorie ignorée.
 *
 * @return array<string, string> Les identifiants par étiquette.
 */
function sourceVariee(): array
{
    $source = DB::connection('source');
    $comptes = [
        'admin' => Source::compte($source, ['email' => 'admin@exemple.test'], 'Alice Administratrice'),
        'relais' => Source::compte($source, ['email' => 'relais.actif@exemple.test'], 'Roméo Relais'),
        'attente' => Source::compte($source, ['email' => 'relais.attente@exemple.test'], 'Attente Fictive'),
        'suspendu' => Source::compte($source, ['email' => 'relais.suspendu@exemple.test'], 'Suspendu Fictif'),
        'majuscules' => Source::compte($source, ['email' => ' Majuscules@Exemple.TEST '], 'Maj Fictive'),
        'non_confirme' => Source::compte($source, ['email' => 'non.confirme@exemple.test', 'email_confirmed_at' => null], 'Nina Nonconfirmée'),
        'sans_profil' => Source::compte($source, ['email' => 'sans.profil@exemple.test'], null),
        'ban_expire' => Source::compte($source, ['email' => 'ban.expire@exemple.test', 'banned_until' => '2020-01-01 00:00:00+00'], 'Ban Expiré'),
        'google' => Source::compte($source, ['email' => 'google@exemple.test', 'encrypted_password' => ''], 'Gaëlle Google'),
        'supprime' => Source::compte($source, ['email' => 'supprime@exemple.test', 'deleted_at' => '2026-06-01 00:00:00+00'], 'Sam Supprimé'),
        'banni' => Source::compte($source, ['email' => 'banni@exemple.test', 'banned_until' => '2099-01-01 00:00:00+00'], 'Bruno Banni'),
        'anonyme' => Source::compte($source, ['email' => 'anonyme@exemple.test', 'is_anonymous' => true], 'Anne Anonyme'),
        'sans_email' => Source::compte($source, ['email' => null], 'Sans Courriel'),
        'hash_inconnu' => Source::compte($source, ['email' => 'hash@exemple.test', 'encrypted_password' => '$argon2id$v=19$m=65536,t=3,p=4$abc$def'], 'Hector Hash'),
    ];

    Source::relais($source, $comptes['relais']);
    Source::relais($source, $comptes['attente'], 'en_attente');
    Source::relais($source, $comptes['suspendu'], 'suspendu');
    Source::relais($source, $comptes['google']);
    Source::administrateur($source, $comptes['admin']);
    Source::administrateur($source, $comptes['supprime']);

    return $comptes;
}

test('les comptes sont repris avec leur identifiant, leur adresse en minuscules et leur nom', function () {
    $comptes = sourceVariee();

    [$code] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(0);

    $majuscules = User::query()->findOrFail($comptes['majuscules']);
    expect($majuscules->email)->toBe('majuscules@exemple.test')
        ->and($majuscules->name)->toBe('Maj Fictive')
        ->and($majuscules->email_verified_at?->toDateTimeString())->toBe('2026-03-01 08:00:00');

    expect(User::query()->findOrFail($comptes['non_confirme'])->email_verified_at)->toBeNull()
        ->and(User::query()->findOrFail($comptes['sans_profil'])->name)->toBe('Sans nom')
        ->and(User::query()->findOrFail($comptes['ban_expire'])->email)->toBe('ban.expire@exemple.test')
        ->and(User::query()->findOrFail($comptes['admin'])->created_at?->toDateTimeString())->toBe('2026-02-01 08:00:00');
});

test('chaque catégorie de compte ignoré a son compteur et personne d\'autre n\'est écarté', function () {
    $comptes = sourceVariee();

    $rapport = app(ReprendreDepuisSupabase::class)->handle(false, false, false, fn () => null)->nombres();

    expect($rapport)->toMatchArray([
        'comptes.lus' => 14,
        'comptes.repris' => 8,
        'comptes.non_confirmes' => 1,
        'ignore.compte.supprime' => 1,
        'ignore.compte.anonyme' => 1,
        'ignore.compte.sans_email' => 1,
        'ignore.compte.banni' => 1,
        'ignore.compte.sans_mot_de_passe' => 1,
        'ignore.compte.mot_de_passe_inconnu' => 1,
    ]);

    app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null);

    foreach (['supprime', 'banni', 'anonyme', 'sans_email', 'google', 'hash_inconnu'] as $etiquette) {
        expect(User::query()->whereKey($comptes[$etiquette])->exists())->toBeFalse("Le compte « $etiquette » ne doit pas être repris.");
    }
});

test('les relais actifs reçoivent le rôle relais, les administrateurs le rôle administrateur, et rien d\'autre', function () {
    $comptes = sourceVariee();

    $rapport = app(ReprendreDepuisSupabase::class)->handle(true, false, false, fn () => null)->nombres();

    expect(User::role(Role::Relais->value)->pluck('id')->all())->toBe([$comptes['relais']])
        ->and(User::role(Role::Administrateur->value)->pluck('id')->all())->toBe([$comptes['admin']])
        ->and(DB::table('model_has_roles')->count())->toBe(2)
        ->and($rapport)->toMatchArray([
            'roles.relais' => 1,
            'roles.administrateur' => 1,
            'relais.en_attente' => 1,
            'relais.suspendus' => 1,
            'relais.compte_non_repris' => 1,
            'admins.compte_non_repris' => 1,
        ]);
});

test('la double vérification de Supabase n\'est pas reprise', function () {
    sourceVariee();

    lancerLaReprise(['--ecrire' => true]);

    expect(User::query()->count())->toBe(8)
        ->and(User::query()->whereNotNull('two_factor_secret')->orWhereNotNull('two_factor_recovery_codes')->orWhereNotNull('two_factor_confirmed_at')->count())->toBe(0);
});

test('deux adresses qui se confondent en minuscules arrêtent tout, sans rien écrire ni citer d\'adresse', function () {
    $source = DB::connection('source');
    $un = Source::compte($source, ['email' => 'Doublon@exemple.test'], 'Premier Fictif');
    $deux = Source::compte($source, ['email' => 'doublon@exemple.test'], 'Second Fictif');
    Source::compte($source, ['email' => 'autre@exemple.test'], 'Autre Fictif');

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(1)
        ->and($sortie)->toContain($un)->toContain($deux)
        ->and($sortie)->not->toContain('exemple.test')
        ->and(User::query()->count())->toBe(0);
});

test('le hash bcrypt $2a$ de GoTrue est converti en $2y$ et reste le même mot de passe', function () {
    $source = DB::connection('source');
    $va = Source::compte($source, ['email' => 'va@exemple.test'], 'Va Fictif');
    $b = Source::compte($source, ['email' => 'b@exemple.test', 'encrypted_password' => '$2b$10$RhDFmA3CUTaz61ttTKJAuuDOywcofJ74iv7pwfa2zM4DdFD7JtR0W'], 'Bé Fictif');

    lancerLaReprise(['--ecrire' => true]);

    $hashVa = User::query()->findOrFail($va)->getRawOriginal('password');

    expect(Source::HASH_2A)->toStartWith('$2a$')
        ->and($hashVa)->toStartWith('$2y$10$')
        ->and(Hash::check(Source::MOT_DE_PASSE, $hashVa))->toBeTrue()
        ->and(Hash::check('mauvais', $hashVa))->toBeFalse()
        ->and(Hash::check(Source::MOT_DE_PASSE, User::query()->findOrFail($b)->getRawOriginal('password')))->toBeTrue();
});

test('un compte repris se connecte par Fortify avec son ancien mot de passe', function () {
    $source = DB::connection('source');
    $compte = Source::compte($source, ['email' => 'Connexion@Exemple.Test'], 'Connexion Fictive');

    lancerLaReprise(['--ecrire' => true]);

    $this->post(route('login.store'), ['email' => 'connexion@exemple.test', 'password' => Source::MOT_DE_PASSE])
        ->assertRedirect(route('mon-compte'));

    $this->assertAuthenticatedAs(User::query()->findOrFail($compte));
});

test('un compte repris ne se connecte pas avec un autre mot de passe', function () {
    Source::compte(DB::connection('source'), ['email' => 'refus@exemple.test'], 'Refus Fictif');

    lancerLaReprise(['--ecrire' => true]);

    $this->post(route('login.store'), ['email' => 'refus@exemple.test', 'password' => 'autre-mot-de-passe'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('plus de comptes que la taille d\'un lot sont tous repris', function () {
    DB::connection('source')->unprepared(<<<'SQL'
        insert into auth.users (id, email, encrypted_password, email_confirmed_at, created_at)
        select gen_random_uuid(), 'masse' || n || '@exemple.test', '$2a$10$dO1whhXkgsSjuvwktgYWoO7C0201muBvEdtOdhNxcOetzOL4xsCBi', now(), now()
        from generate_series(1, 1201) as n
        SQL);

    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);

    expect($code)->toBe(0)
        ->and(User::query()->count())->toBe(1201)
        ->and($sortie)->toContain('comptes écrits : 1201');
});

test('un relais suspendu le reste après la reprise : se porter candidat à nouveau ne lève pas la suspension', function () {
    $id = Source::compte(DB::connection('source'));
    Source::relais(DB::connection('source'), $id, 'suspendu');
    lancerLaReprise(['--ecrire' => true]);
    $personne = User::findOrFail($id);

    $this->actingAs($personne)->post(route('candidature.demander'), ['accord' => '1'])->assertConflict();
    $this->get(route('candidature.index'))->assertOk()->assertSee('Accès suspendu');
    expect($personne->estRelais())->toBeFalse();

    $agent = agentInterne();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.relais.traiter', RelayApplication::sole()), ['geste' => 'retablir', 'revision' => 1])
        ->assertSessionHasNoErrors();
    expect($personne->estRelais())->toBeTrue();
});
