<?php

use App\Http\Middleware\ExigerAdministration;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\AdresseDuCompte;
use App\Notifications\ConfirmerNouvelleAdresse;
use Dom\HTMLDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

const PHRASE_ADRESSE = 'Votre adresse n’a pas encore changé. Si la nouvelle peut servir, un courrier vient d’y partir : ouvrez son lien dans l’heure.';

beforeEach(fn () => Notification::fake());

function demanderAdresse(User $compte, string $adresse, string $motDePasse = 'password'): TestResponse
{
    return test()->actingAs($compte)->from(route('mon-compte.profil'))
        ->put('/user/profile-information', ['email' => $adresse, 'current_password' => $motDePasse]);
}

function lienPour(string $adresse): ?string
{
    $lien = null;
    Notification::assertSentOnDemand(ConfirmerNouvelleAdresse::class, function ($message, $canaux, AnonymousNotifiable $a) use ($adresse, &$lien) {
        if ($a->routes['mail'] === $adresse) {
            $lien = $message->toMail($a)->actionUrl;
        }

        return true;
    });

    return $lien;
}

/** Chaque appareil garde sa propre session en base : aucune mémoire commune entre deux requêtes. */
function appareil(?string $session = null): mixed
{
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    foreach (['session.store', 'redirect', 'auth.driver'] as $service) {
        app()->forgetInstance($service);
    }

    return test()->withCookie(config('session.cookie'), $session ?? Str::random(40));
}

function connecterAppareil(User $compte, string $motDePasse = 'password'): string
{
    $reponse = appareil()->post(route('login.store'), ['email' => $compte->email, 'password' => $motDePasse])->assertRedirect(route('mon-compte'));

    return $reponse->getCookie(config('session.cookie'))->getValue();
}

function reglageOuvert(TestResponse $page): array
{
    $doc = HTMLDocument::createFromString($page->assertOk()->getContent(), LIBXML_NOERROR);
    $blocs = iterator_to_array($doc->querySelectorAll('details[name="reglages-compte"]'));
    expect($blocs)->toHaveCount(3);

    return array_values(array_map(fn ($bloc) => $bloc->id, array_filter($blocs, fn ($bloc) => $bloc->hasAttribute('open'))));
}

test('le profil sépare identité et sécurité, sans formulaire ouvert et avec la règle du mot de passe avant toute erreur', function () {
    $page = $this->actingAs(User::factory()->create())->get(route('mon-compte.profil'));

    expect(reglageOuvert($page))->toBe([]);
    $page->assertSeeTextInOrder(['Informations générales', 'Nom', 'Adresse e-mail', 'Sécurité', 'Mot de passe', 'Double vérification', 'Désactivée', 'Autres appareils', 'Fermer mon compte'])
        ->assertSeeText('Au moins 8 caractères.');
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelectorAll('main details[open]'))->toHaveCount(0)
        ->and($doc->querySelector('#reglage-sessions summary')->textContent)->toContain('Autres appareils');
});

test('le nom change partout, sans mot de passe', function () {
    $compte = User::factory()->create(['name' => 'Ancien Nom']);

    $this->actingAs($compte)->put('/user/profile-information', ['name' => '  Nouveau   Nom '])
        ->assertRedirect(route('mon-compte.profil'))->assertSessionHas('status', 'Votre nom est à jour.');

    expect($compte->fresh())->name->toBe('Nouveau Nom')->email->toBe($compte->email)
        ->and($compte->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('mon-compte'))->assertSeeText('Nouveau Nom')->assertDontSee('Ancien Nom');
    Notification::assertNothingSent();
});

test('un nom vide rouvre son seul réglage', function () {
    $compte = User::factory()->create();
    $page = $this->actingAs($compte)->from(route('mon-compte.profil'))->followingRedirects()->put('/user/profile-information', ['name' => ' ']);

    expect(reglageOuvert($page))->toBe(['reglage-nom'])->and($compte->fresh()->name)->toBe($compte->name);
});

test('un mauvais mot de passe actuel ne change pas l’adresse et garde ce qui est écrit', function () {
    $compte = User::factory()->create();
    $this->followingRedirects();
    $page = demanderAdresse($compte, 'nouvelle@example.test', 'pas-le-bon');

    expect(reglageOuvert($page))->toBe(['reglage-adresse'])->and($compte->fresh()->email)->toBe($compte->email);
    $page->assertSeeText('Ce n’est pas votre mot de passe actuel.')->assertSee('value="nouvelle@example.test"', false)->assertDontSee('pas-le-bon');
    Notification::assertNothingSent();
});

test('sans mot de passe actuel, ni l’adresse ni le mot de passe ne changent', function () {
    $compte = User::factory()->create();
    $this->actingAs($compte)->put('/user/profile-information', ['name' => 'Autre', 'email' => 'nouvelle@example.test'])
        ->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');
    $this->put('/user/password', ['password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase'])
        ->assertSessionHasErrorsIn('updatePassword', 'current_password');

    expect($compte->fresh())->name->toBe($compte->name)->email->toBe($compte->email)->password->toBe($compte->password);
});

test('l’ancienne adresse ouvre le compte jusqu’à la confirmation, puis plus jamais', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);

    demanderAdresse($compte, 'Nouvelle@Example.test')->assertRedirect(route('mon-compte.profil'))->assertSessionHas('status', PHRASE_ADRESSE);
    expect($compte->fresh())->email->toBe('ancienne@example.test')->email_verified_at->not->toBeNull();
    $this->get(route('mon-compte.profil'))->assertOk()->assertSeeText('nouvelle@example.test');

    $this->post(route('logout'));
    $this->post(route('login.store'), ['email' => 'nouvelle@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => 'ancienne@example.test', 'password' => 'password'])->assertRedirect(route('mon-compte'));

    $lien = lienPour('nouvelle@example.test');
    $this->get($lien)->assertRedirect(route('mon-compte.profil'))->assertSessionHas('status');
    expect($compte->fresh())->email->toBe('nouvelle@example.test')->email_verified_at->not->toBeNull();
    $this->get($lien)->assertSessionHasNoErrors()->assertSessionHas('status');

    $this->post(route('logout'));
    $this->post(route('login.store'), ['email' => 'ancienne@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => 'nouvelle@example.test', 'password' => 'password'])->assertRedirect(route('mon-compte'));
});

test('l’ancienne adresse est prévenue à la demande et au changement, sans lire la nouvelle', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    demanderAdresse($compte, 'nouvelle@example.test');
    $this->get(lienPour('nouvelle@example.test'));

    foreach ([false, true] as $changee) {
        Notification::assertSentOnDemand(AdresseDuCompte::class, fn ($message, $canaux, $a) => $message->changee === $changee
            && $a->routes['mail'] === 'ancienne@example.test'
            && ! str_contains((string) $message->toMail($a)->render(), 'nouvelle@example.test'));
    }
});

test('une adresse déjà prise se lit comme une adresse libre, et aucun lien n’y part', function () {
    User::factory()->create(['email' => 'prise@example.test']);
    $lire = function (string $adresse): array {
        $compte = User::factory()->create(['name' => 'Même Personne', 'email' => 'moi@example.test']);
        $reponse = demanderAdresse($compte, $adresse);
        $lu = [$reponse->status(), $reponse->headers->get('Location'), session('status'), session('errors')?->all()];
        $page = HTMLDocument::createFromString($this->get(route('mon-compte.profil'))->getContent(), LIBXML_NOERROR)->querySelector('main')->textContent;
        $compte->forceFill(['email' => Str::uuid().'@example.test'])->save();

        return [...$lu, str_replace($adresse, 'ADRESSE', $page)];
    };

    expect($lire('prise@example.test'))->toBe($lire('libre@example.test'));
    expect(lienPour('prise@example.test'))->toBeNull()->and(lienPour('libre@example.test'))->toBeString();
});

test('une adresse prise entre la demande et le clic reste à son titulaire', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    demanderAdresse($compte, 'nouvelle@example.test');
    $autre = User::factory()->create(['email' => 'nouvelle@example.test']);

    $this->get(lienPour('nouvelle@example.test'))->assertSessionHasErrors('adresse');
    expect($compte->fresh()->email)->toBe('ancienne@example.test')->and($autre->fresh()->email)->toBe('nouvelle@example.test');
});

test('le lien ne vaut ni pour un autre compte, ni modifié, ni après une heure, ni après une nouvelle demande', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    demanderAdresse($compte, 'premiere@example.test');
    $premier = lienPour('premiere@example.test');

    $this->actingAs($autre = User::factory()->create())->get($premier)->assertSessionHasErrors('adresse');
    $this->actingAs($compte)->get($premier.'0')->assertSessionHasErrors('adresse');
    expect($autre->fresh()->email)->toBe($autre->email);

    demanderAdresse($compte, 'seconde@example.test');
    $this->get($premier)->assertSessionHasErrors('adresse');
    $second = lienPour('seconde@example.test');
    $this->travel(61)->minutes();
    $this->get($second)->assertSessionHasErrors('adresse');
    expect($compte->fresh()->email)->toBe('ancienne@example.test');
});

test('une personne déconnectée se connecte, puis son lien confirme', function () {
    $compte = User::factory()->create();
    demanderAdresse($compte, 'nouvelle@example.test');
    $lien = lienPour('nouvelle@example.test');
    $this->post(route('logout'));

    $this->get($lien)->assertRedirect(route('login'));
    $suite = $this->post(route('login.store'), ['email' => $compte->email, 'password' => 'password'])->headers->get('Location');
    $this->get($suite)->assertRedirect(route('mon-compte.profil'));
    expect($compte->fresh()->email)->toBe('nouvelle@example.test');
});

test('un lien de mot de passe oublié parti avant le changement ne vaut plus', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    $jeton = app('auth.password.broker')->createToken($compte);
    demanderAdresse($compte, 'nouvelle@example.test');
    $this->get(lienPour('nouvelle@example.test'));
    $this->post(route('logout'));

    foreach (['ancienne@example.test', 'nouvelle@example.test'] as $adresse) {
        $this->post(route('password.update'), ['token' => $jeton, 'email' => $adresse, 'password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase'])
            ->assertSessionHasErrors('email');
    }
    expect(Hash::check('password', $compte->fresh()->password))->toBeTrue();
});

test('changer d’adresse garde les accès aux écoles et laisse l’invitation à l’adresse invitée', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    $site = Campus::factory()->publiee()->create(['public_number' => 710201, 'public_slug' => 'ecole-fictive']);
    $mandat = SchoolMembership::factory()->for($compte)->for($site->institution)->create(['campus_id' => null]);
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->pour('ancienne@example.test')->create();
    $avant = $mandat->fresh()->getAttributes();
    $this->actingAs($compte)->get(route('mon-compte'))->assertSee(route('mon-compte.invitations.accepter', $invitation));

    demanderAdresse($compte, 'nouvelle@example.test');
    $this->get(lienPour('nouvelle@example.test'));
    $this->actingAs($compte->fresh());

    expect($mandat->fresh()->getAttributes())->toBe($avant)->and($invitation->fresh()->email)->toBe('ancienne@example.test');
    $this->get(route('ecole.page.espace', ['numero' => '710201']))->assertOk();
    $this->get(route('mon-compte'))->assertDontSee(route('mon-compte.invitations.accepter', $invitation));
    $this->post(route('mon-compte.invitations.accepter', $invitation));
    expect($invitation->fresh()->accepted_at)->toBeNull();
});

test('le nouveau mot de passe ferme les autres appareils et garde celui-ci', function () {
    config(['session.driver' => 'database']);
    $compte = User::factory()->create();
    $ici = connecterAppareil($compte);
    $ailleurs = connecterAppareil($compte);
    appareil($ailleurs)->get(route('mon-compte'))->assertOk();

    appareil($ici)->from(route('mon-compte.profil'))->put('/user/password', [
        'current_password' => 'password', 'password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase',
    ])->assertRedirect(route('mon-compte.profil'))->assertSessionHasNoErrors();

    appareil($ici)->get(route('mon-compte.profil'))->assertOk()->assertSeeText('Votre mot de passe est changé.');
    appareil($ailleurs)->get(route('mon-compte'))->assertRedirect(route('login'));
    expect($compte->fresh()->remember_token)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $compte->id)->pluck('id')->all())->toBe([$ici]);
    appareil()->post(route('login.store'), ['email' => $compte->email, 'password' => 'password'])->assertSessionHasErrors('email');
    connecterAppareil($compte, 'une-autre-phrase');
});

test('un refus rouvre le mot de passe, dit pourquoi et ne ferme aucun appareil', function (array $champs, string $phrase) {
    config(['session.driver' => 'database']);
    $compte = User::factory()->create();
    $ici = connecterAppareil($compte);
    $ailleurs = connecterAppareil($compte);

    appareil($ici)->from(route('mon-compte.profil'))->put('/user/password', [
        'current_password' => 'password', 'password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase', ...$champs,
    ])->assertRedirect(route('mon-compte.profil'));
    $page = appareil($ici)->get(route('mon-compte.profil'))->assertSeeText($phrase);

    expect(reglageOuvert($page))->toBe(['reglage-mot-de-passe'])->and(Hash::check('password', $compte->fresh()->password))->toBeTrue();
    appareil($ailleurs)->get(route('mon-compte'))->assertOk();
})->with([
    'mauvais mot de passe actuel' => [['current_password' => 'pas-le-bon'], 'Ce n’est pas votre mot de passe actuel.'],
    'trop court' => [['password' => 'court', 'password_confirmation' => 'court'], 'au moins 8 caractères'],
]);

test('cinq essais ratés ferment la porte une minute, même au bon mot de passe', function () {
    $compte = User::factory()->create();
    foreach (range(1, 5) as $_) {
        demanderAdresse($compte, 'nouvelle@example.test', 'pas-le-bon');
    }
    demanderAdresse($compte, 'nouvelle@example.test')->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');
    Notification::assertNothingSent();

    $this->travel(61)->seconds();
    demanderAdresse($compte, 'nouvelle@example.test')->assertSessionHas('status', PHRASE_ADRESSE);
});

test('les courriers d’un même compte sont limités', function () {
    $compte = User::factory()->create();
    foreach (range(1, 5) as $n) {
        demanderAdresse($compte, "essai{$n}@example.test")->assertSessionHas('status');
    }
    demanderAdresse($compte, 'essai6@example.test')->assertSessionHasErrorsIn('updateProfileInformation', 'email');
    expect(lienPour('essai6@example.test'))->toBeNull();
});

test('un compte Google sans mot de passe lit quoi faire, et rien ne change sans mot de passe', function () {
    $compte = User::factory()->create(['password' => null, 'google_subject' => 'connu', 'email' => 'google@example.test']);
    $this->actingAs($compte)->get(route('mon-compte.profil'))->assertOk()
        ->assertSeeText('Vous entrez avec Google')->assertSeeText('Mot de passe oublié ?')
        ->assertDontSee('name="current_password"', false);

    demanderAdresse($compte, 'nouvelle@example.test', '')->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');
    demanderAdresse($compte, 'nouvelle@example.test', 'devine')->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');
    expect($compte->fresh()->email)->toBe('google@example.test');
    Notification::assertNothingSent();
});

test('l’administration redemande le second facteur après un nouveau mot de passe et le garde après une nouvelle adresse', function () {
    $agent = agentInterne();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin'))->assertOk();

    demanderAdresse($agent, 'nouvelle@example.test');
    $this->get(lienPour('nouvelle@example.test'));
    expect($agent->fresh())->two_factor_secret->toBe($agent->two_factor_secret)->two_factor_confirmed_at->not->toBeNull()
        ->and($agent->fresh()->peutEnInterne('entrer'))->toBeTrue();

    $this->put('/user/password', ['current_password' => 'password', 'password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase'])
        ->assertSessionHasNoErrors();
    expect(session(ExigerAdministration::CLE_SESSION.'.version'))->not->toBe($agent->fresh()->authVersion());
    $this->get(route('admin'))->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => 'nouvelle@example.test', 'password' => 'une-autre-phrase'])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('le journal garde chaque geste sans nom, adresse ni mot de passe', function () {
    $compte = User::factory()->create(['email' => 'ancienne@example.test']);
    $this->actingAs($compte)->put('/user/profile-information', ['name' => 'Nom Nouveau']);
    demanderAdresse($compte, 'nouvelle@example.test');
    $this->get(lienPour('nouvelle@example.test'));
    $this->put('/user/password', ['current_password' => 'password', 'password' => 'une-autre-phrase', 'password_confirmation' => 'une-autre-phrase']);

    $lignes = Activity::query()->where('log_name', 'compte')->orderBy('id')->get();
    expect($lignes->pluck('event')->all())->toBe(['nom_change', 'adresse_demandee', 'adresse_changee', 'mot_de_passe_change'])
        ->and($lignes->pluck('causer_id')->unique()->all())->toBe([$compte->id])
        ->and($lignes->toJson())->not->toContain('example.test', 'Nom Nouveau', 'une-autre-phrase');
});

test('une double vérification active indique son état et ouvre les codes uniquement au retour de leur création', function () {
    $compte = User::factory()->withTwoFactor()->create();
    $code = $compte->recoveryCodes()[0];
    $url = route('mon-compte.profil');
    $page = $this->actingAs($compte)->get($url)->assertOk()->assertDontSee($code);
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelector('#reglage-double summary')->textContent)->toContain('Activée')
        ->and($doc->querySelector('#reglage-double[open]'))->toBeNull();

    $creation = $this->withSession(['status' => 'recovery-codes-generated'])->get($url)->assertOk()->assertSee($code);
    $doc = HTMLDocument::createFromString($creation->getContent(), LIBXML_NOERROR);
    expect($doc->querySelector('#reglage-double[open] .co-codes'))->not->toBeNull();
});

test('la fermeture des autres sessions garde son erreur visible sans réafficher le mot de passe', function () {
    $url = route('mon-compte.profil');
    $page = $this->actingAs(User::factory()->create())->from($url)->followingRedirects()
        ->post(route('mon-compte.sessions.fermer'), ['mot_de_passe_sessions' => 'secret-fictif-incorrect'])
        ->assertOk()->assertDontSee('secret-fictif-incorrect');
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelectorAll('main [role="alert"]'))->toHaveCount(1)
        ->and($doc->querySelector('#reglage-sessions[open] .erreur[autofocus]'))->not->toBeNull();
});
