<?php

use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concurrence\ServeurHttp;

/**
 * Un vrai serveur HTTP dans son propre processus ; les retraits viennent d'autres processus. Chaque test
 * reprend la même session, sans reconnexion, et regarde la réponse à la requête SUIVANTE.
 */
beforeEach(function () {
    $this->serveur = ServeurHttp::demarrer($this->environnementEnfant());
});

afterEach(function () {
    $this->serveur->arreter();
});

function codeDuMoment(User $compte): string
{
    return app(Google2FA::class)->getCurrentOtp(decrypt($compte->two_factor_secret));
}

/**
 * Un directeur de tout l'établissement connecté sur le serveur, son mandat et son site.
 *
 * @return array{directeur: User, mandat: SchoolMembership, site: Campus}
 */
function directeurConnecte(object $test): array
{
    $site = Campus::factory()->publiee()->create(['label' => 'Site du Plateau']);
    $directeur = User::factory()->create();
    $mandat = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($directeur)->create();

    $test->serveur->seConnecter($directeur->email);

    expect($test->serveur->get('/mon-ecole/invitations')->getStatusCode())->toBe(200);

    return compact('directeur', 'mandat', 'site');
}

it('refuse à la requête suivante un directeur dont le mandat vient d\'être retiré par un autre processus', function () {
    ['mandat' => $mandat] = directeurConnecte($this);
    $page = (string) $this->serveur->get('/mon-ecole/invitations')->getBody();
    expect($page)->toContain('Site du Plateau');

    $retrait = $this->resultat($this->lancerActeur('retirer', ['mandat' => $mandat->id, 'auteur' => compteAdministrateur()->id], parBarriere: false));

    expect($retrait['ok'])->toBeTrue()
        ->and($this->serveur->get('/mon-ecole/invitations')->getStatusCode())->toBe(403)
        ->and($this->serveur->get('/mon-compte')->getStatusCode())->toBe(200);
});

it('refuse à la requête suivante un directeur suspendu, puis le rouvre dès son rétablissement', function () {
    ['mandat' => $mandat] = directeurConnecte($this);
    $auteur = compteAdministrateur();

    $this->resultat($this->lancerActeur('suspendre', ['mandat' => $mandat->id, 'auteur' => $auteur->id], parBarriere: false));
    expect($this->serveur->get('/mon-ecole/invitations')->getStatusCode())->toBe(403);

    $this->resultat($this->lancerActeur('retablir', ['mandat' => $mandat->id, 'auteur' => $auteur->id], parBarriere: false));
    expect($this->serveur->get('/mon-ecole/invitations')->getStatusCode())->toBe(200);
});

it('ne montre plus un site retiré et n\'invite plus dessus à la requête suivante', function (string $geste) {
    ['site' => $site] = directeurConnecte($this);
    $autre = Campus::factory()->publiee()->create(['institution_id' => $site->institution_id, 'label' => 'Site de Moungali']);

    expect((string) $this->serveur->get('/mon-ecole/invitations')->getBody())->toContain('Site du Plateau', 'Site de Moungali');

    $this->resultat($this->lancerActeur($geste, ['site' => $site->id], parBarriere: false));

    $page = (string) $this->serveur->get('/mon-ecole/invitations')->getBody();
    expect($page)->not->toContain('Site du Plateau')
        ->and($page)->toContain('Site de Moungali');

    $reponse = $this->serveur->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'nouvelle@exemple.test', 'campus_id' => $site->id]);
    expect($reponse->getStatusCode())->toBeIn([302, 403, 404, 422])
        ->and(SchoolInvitation::query()->count())->toBe(0);
})->with(['retirer-site', 'supprimer-site']);

it('refuse à la requête suivante un directeur dont l\'établissement est supprimé', function () {
    ['site' => $site] = directeurConnecte($this);

    $this->resultat($this->lancerActeur('supprimer-etablissement', ['institution' => $site->institution_id], parBarriere: false));

    expect($this->serveur->get('/mon-ecole/invitations')->getStatusCode())->toBe(403);
});

/**
 * Un compte avec double vérification, connecté sur le serveur avec son code ; il peut avoir ou non le rôle administrateur.
 */
function administrateurConnecte(object $test, bool $administrateur = true): User
{
    $compte = User::factory()->withTwoFactor()->create();
    $administrateur && $compte->assignRole('administrateur');

    $test->serveur->seConnecter($compte->email, code: codeDuMoment($compte));

    return $compte;
}

it('refuse /admin à la requête suivante quand un autre processus retire le rôle administrateur', function () {
    $compte = administrateurConnecte($this);

    expect($this->serveur->get('/admin')->getStatusCode())->toBe(200)
        ->and(DB::table('sessions')->where('user_id', $compte->id)->exists())->toBeTrue();

    $this->resultat($this->lancerActeur('retirer-role-administrateur', ['compte' => $compte->id], parBarriere: false));

    expect($this->serveur->get('/admin')->getStatusCode())->toBe(403);
});

it('ne garde jamais une attribution de rôle dans le cache : retirée ou ajoutée en SQL brut, elle vaut à la requête suivante', function () {
    $compte = administrateurConnecte($this);
    expect($this->serveur->get('/admin')->getStatusCode())->toBe(200);

    // Le cache de Spatie est chaud, dans la base, vu de tous les processus : il ne garde que les définitions.
    app(PermissionRegistrar::class)->getPermissions();
    $cache = DB::table('cache')->where('key', 'like', '%spatie.permission.cache')->first();
    expect($cache)->not->toBeNull('Le cache des rôles doit être en service.')
        ->and($cache->value)->not->toContain($compte->id);

    $role = DB::table('roles')->where('name', 'administrateur')->value('id');
    $attribution = ['role_id' => $role, 'model_type' => $compte->getMorphClass(), 'model_id' => $compte->id];

    // Aucun appel à Spatie : son cache n'est pas vidé, et le serveur ne peut le savoir que par la base.
    DB::table('model_has_roles')->where($attribution)->delete();
    expect($this->serveur->get('/admin')->getStatusCode())->toBe(403);

    DB::table('model_has_roles')->insert($attribution);
    expect($this->serveur->get('/admin')->getStatusCode())->toBe(200);
});

it('donne accès à /admin dès l\'attribution du rôle à un compte déjà connecté avec son second facteur', function () {
    $compte = administrateurConnecte($this, administrateur: false);

    expect($this->serveur->get('/admin')->getStatusCode())->toBe(403);

    $this->resultat($this->lancerActeur('attribuer-role-administrateur', ['compte' => $compte->id], parBarriere: false));

    expect($this->serveur->get('/admin')->getStatusCode())->toBe(200);
});
