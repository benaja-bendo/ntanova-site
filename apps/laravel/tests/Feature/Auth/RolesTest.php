<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role as RoleModel;

test('le seeder crée les deux rôles globaux sans doublon', function () {
    $this->seed(RoleSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(RoleModel::query()->orderBy('name')->pluck('guard_name', 'name')->all())
        ->toBe(['administrateur' => 'web', 'relais' => 'web']);
});

test('un compte n’a aucun rôle à l’inscription', function () {
    $this->post(route('register'), [
        'name' => 'Nouvelle Personne',
        'email' => 'nouvelle@example.test',
        'password' => 'un-mot-de-passe-solide',
        'password_confirmation' => 'un-mot-de-passe-solide',
    ]);

    expect(User::where('email', 'nouvelle@example.test')->firstOrFail()->roles)->toBeEmpty();
});

test('role:attribuer donne le rôle, le journalise et se rejoue sans doublon', function () {
    $user = User::factory()->create(['email' => 'direction@example.test']);

    $this->artisan('role:attribuer', ['email' => 'Direction@example.test', 'role' => 'administrateur'])
        ->expectsOutput('Rôle attribué.')
        ->assertSuccessful();
    $this->artisan('role:attribuer', ['email' => 'direction@example.test', 'role' => 'administrateur'])
        ->expectsOutput('Ce compte a déjà ce rôle : rien à faire.')
        ->assertSuccessful();

    expect($user->fresh()->hasRole(Role::Administrateur))->toBeTrue()
        ->and($user->roles()->count())->toBe(1);

    $entree = Activity::query()->sole();
    expect($entree->subject->is($user))->toBeTrue()
        ->and($entree->causer_id)->toBeNull()
        ->and($entree->description)->toBe('Rôle attribué')
        ->and($entree->properties->all())->toBe(['par' => 'console', 'role' => 'administrateur', 'geste' => 'attribuer'])
        ->and($entree->created_at)->not->toBeNull();
});

test('role:retirer retire le rôle, le journalise et se rejoue sans doublon', function () {
    $user = User::factory()->create();
    $this->seed(RoleSeeder::class);
    $user->assignRole(Role::Relais);

    $this->artisan('role:retirer', ['email' => $user->email, 'role' => 'relais'])
        ->expectsOutput('Rôle retiré.')
        ->assertSuccessful();
    $this->artisan('role:retirer', ['email' => $user->email, 'role' => 'relais'])
        ->expectsOutput('Ce compte n’a pas ce rôle : rien à faire.')
        ->assertSuccessful();

    expect($user->fresh()->hasRole(Role::Relais))->toBeFalse();

    $entree = Activity::query()->sole();
    expect($entree->description)->toBe('Rôle retiré')
        ->and($entree->properties['geste'])->toBe('retirer');
});

test('les commandes refusent un rôle inconnu et une adresse inconnue sans rien écrire', function (string $commande) {
    $user = User::factory()->create();

    $this->artisan($commande, ['email' => $user->email, 'role' => 'superviseur'])->assertFailed();
    $this->artisan($commande, ['email' => 'inconnue@example.test', 'role' => 'relais'])->assertFailed();

    expect(Activity::query()->count())->toBe(0)
        ->and($user->fresh()->roles)->toBeEmpty();
})->with(['role:attribuer', 'role:retirer']);

test('le journal ne contient ni adresse ni secret', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->artisan('role:attribuer', ['email' => $user->email, 'role' => 'relais']);

    $contenu = Activity::query()->sole()->toJson();
    expect($contenu)->not->toContain($user->email)
        ->and($contenu)->not->toContain('password')
        ->and($contenu)->not->toContain('two_factor');
});
