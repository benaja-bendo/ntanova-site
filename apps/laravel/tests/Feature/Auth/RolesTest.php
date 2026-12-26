<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role as RoleModel;

test('le seeder crée les rôles globaux sans doublon', function () {
    $this->seed(RoleSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(RoleModel::query()->orderBy('name')->pluck('guard_name', 'name')->all())
        ->toBe(array_fill_keys(['administrateur', 'assistance', 'decideur', 'fondateur', 'gestionnaire_acces', 'publication', 'relais', 'relecteur'], 'web'));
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

test('role:retirer garde toujours une personne qui peut gérer les accès', function (string $role) {
    $this->seed(RoleSeeder::class);
    [$seule, $aide] = User::factory()->count(2)->create();
    $seule->assignRole($role);
    $aide->assignRole(Role::Assistance);
    $retirer = fn (User $compte, string $role) => $this->artisan('role:retirer', ['email' => $compte->email, 'role' => $role]);

    $retirer($seule, $role)->expectsOutput('C’est la dernière personne qui peut gérer les accès : rien n’a changé. Donne d’abord ce droit à une autre personne avec role:attribuer.')->assertFailed();
    expect($seule->fresh()->peutEnInterne('acces'))->toBeTrue()->and(Activity::query()->count())->toBe(0);
    // Une autre fonction se retire toujours ; et dès qu'une deuxième personne gère les accès, la première peut partir.
    $retirer($aide, 'assistance')->assertSuccessful();
    $aide->assignRole(Role::Administrateur);
    $retirer($seule, $role)->expectsOutput('Rôle retiré.')->assertSuccessful();
    expect($seule->fresh()->peutEnInterne('acces'))->toBeFalse();
})->with(['fondateur', 'administrateur', 'gestionnaire_acces']);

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

test('les fonctions internes ouvrent uniquement les gestes attendus avec second facteur', function (string $nom, array $droits) {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->withTwoFactor()->create();
    $user->assignRole($nom);
    $this->actingAs($user)->get('/admin')->assertRedirect(route('login'));
    $this->actingAs($user)->withSession(preuveDeSecondFacteur($user))->get('/admin')->assertOk();
    foreach (['relire', 'decider', 'publier', 'acces', 'assister'] as $geste) {
        expect($user->peutEnInterne($geste))->toBe(in_array($geste, $droits, true));
    }
    $reponse = $this->get(route('admin.invitations.index'));
    if (in_array('acces', $droits, true)) {
        $reponse->assertOk();
    } else {
        $reponse->assertForbidden();
        $this->post(route('admin.invitations.store'))->assertForbidden();
    }
    $this->assertDatabaseCount('school_memberships', 0);
    User::findOrFail($user->id)->removeRole($nom);
    $this->get('/admin')->assertForbidden();
})->with([
    ['relecteur', ['relire']],
    ['decideur', ['relire', 'decider']],
    ['publication', ['publier']],
    ['gestionnaire_acces', ['acces']],
    ['assistance', ['assister']],
]);

test('une délégation interne se journalise une seule fois sans auto-attribution ni création de super-administrateur', function () {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->withTwoFactor()->create();
    $admin->assignRole('gestionnaire_acces');
    $autre = User::factory()->create();
    $url = route('admin.roles.modifier');
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $champs = ['role' => 'relecteur', 'email' => $autre->email, 'geste' => 'attribuer'];
    $this->post($url, ['email' => $admin->email] + $champs)->assertSessionHasErrors(['email' => 'C’est ton propre compte : un autre membre de l’équipe doit le faire. Rien n’a changé.']);
    expect($admin->peutEnInterne('relire'))->toBeFalse();
    $this->post($url, ['role' => 'administrateur'] + $champs)->assertSessionHasErrors('role');
    relireEtConfirmer($url, $champs)->assertSessionHasNoErrors();
    $this->post($url, $champs)->assertSessionHasErrors(['email' => $autre->name.' a déjà cette fonction. Rien n’a changé.']);
    expect($autre->peutEnInterne('relire'))->toBeTrue();
    expect(Activity::sole()->causer_id)->toBe($admin->id);
    relireEtConfirmer($url, ['geste' => 'retirer'] + $champs)->assertSessionHasNoErrors();
    expect($autre->peutEnInterne('relire'))->toBeFalse();
    $this->assertDatabaseCount('activity_log', 2);
});
