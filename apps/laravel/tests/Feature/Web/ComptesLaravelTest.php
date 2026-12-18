<?php

declare(strict_types=1);

use App\Infrastructure\Postgres\BaseComptes;
use App\Mail\CodeDeRecuperation;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\IdentifiantsRefuses;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\SecuriteDuCompte;
use App\Metier\Acces\SessionFermee;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\PileJetable;

beforeEach(function () {
    if (env('NTANOVA_RECETTE_AUTONOME') !== 'oui') {
        $this->markTestSkipped('Copie portable absente.');
    }
    $this->pdo = app(BaseComptes::class)->connexion();
    $this->pdo->beginTransaction();
    $fictifs = json_decode(file_get_contents('/tmp/ntanova-laravel-autonome/recette.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->comptes = array_column($fictifs['comptes'], null, 'cle');
    config(['ntanova.comptes.pilote' => 'laravel', 'services.google.client_id' => 'recette', 'services.google.client_secret' => 'recette']);
});

afterEach(function () {
    if (isset($this->pdo) && $this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
});

it('conserve le compte et ses accès sans appel Supabase', function (string $nom, array $attendu, array $interdit) {
    $this->post('/connexion', ['courriel' => strtoupper($nom).'@recette.invalid', 'mot_de_passe' => $this->comptes[$nom]['motDePasse']])->assertRedirectToRoute('compte');
    $this->get('/compte/acces')->assertOk()->assertSeeText($attendu)->assertDontSeeText($interdit);
    expect(auth()->id())->toBe(PileJetable::COMPTES[$nom]);
    $this->post('/deconnexion')->assertRedirectToRoute('connexion');
    $this->get('/compte')->assertRedirectToRoute('connexion');
    Http::assertNothingSent();
})->with([
    ['rose', ['Palmiers', 'Mpita', 'Responsable', 'Tient la page'], ['Ouverte']],
    ['paul', ['tout l’établissement'], ['Palmiers']],
    ['theo', ['Centre'], ['Mpita', 'Responsable']],
    ['remi', ['Relais actif'], ['Ouverte']],
    ['nina', ['Aucun', 'Pas relais actif'], ['Ouverte', 'Responsable']],
]);

it('refuse un mauvais mot de passe', function () {
    $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => 'faux'])->assertSessionHasErrors('courriel');
    $this->get('/compte')->assertRedirectToRoute('connexion');
});

it('exige le second facteur de la copie et refuse le rejeu dans une nouvelle session', function () {
    $connexion = fn () => $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => $this->comptes['ada']['motDePasse']])->assertRedirectToRoute('compte');
    $connexion();
    $this->get('/compte/acces')->assertRedirectToRoute('connexion.code')->assertDontSeeText('Ouverte');
    $page = $this->get('/connexion/code')->assertSeeText('secours')->getContent();
    preg_match('/value="([^"]+)"[^>]*>\s*quotidien/', $page, $m);
    $this->post('/connexion/code', ['facteur' => 'autre', 'code' => '123456'])->assertSessionHasErrors('code');
    $preuve = ['facteur' => $m[1], 'code' => PileJetable::codeTotp($this->comptes['ada']['totp'])];
    $retour = $this->post('/connexion/code', $preuve);
    // Deux passages sur la même copie peuvent tomber dans les mêmes trente secondes.
    if (session()->has('errors')) {
        sleep(31 - time() % 30);
        $preuve['code'] = PileJetable::codeTotp($this->comptes['ada']['totp']);
        $retour = $this->post('/connexion/code', $preuve);
    }
    $retour->assertRedirectToRoute('compte.acces');
    $this->get('/compte/acces')->assertSeeText('Ouverte');
    $this->post('/deconnexion');
    $connexion();
    $this->post('/connexion/code', $preuve)->assertSessionHasErrors('code');
    $this->get('/compte/acces')->assertRedirectToRoute('connexion.code')->assertDontSeeText('Ouverte');
    Http::assertNothingSent();
});

it('vérifie le retour Google et ne lie jamais par adresse seule', function (string $sub, bool $confirme, bool $accepte) {
    $faux = new MockHandler([new Response(200, [], '{"access_token":"fictif","token_type":"Bearer"}'), new Response(200, [], json_encode(['sub' => $sub, 'email' => 'rose@recette.invalid', 'email_verified' => $confirme]))]);
    Socialite::driver('google')->setHttpClient(new Client(['handler' => $faux]));
    $depart = $this->get('/connexion/google')->assertRedirect();
    parse_str(parse_url($depart->headers->get('Location'), PHP_URL_QUERY), $parametres);
    expect($parametres['code_challenge_method'])->toBe('S256');
    $retour = $this->get('/connexion/google/retour?code=fictif&state='.$parametres['state']);
    if ($accepte) {
        $retour->assertRedirectToRoute('compte');
        $this->get('/compte')->assertSeeText('Google')->assertDontSeeText('Mot de passe');
        $this->get('/compte/acces')->assertSeeText('Palmiers');
    } else {
        $retour->assertSessionHasErrors('courriel');
        $this->get('/compte')->assertRedirectToRoute('connexion');
    }
    expect($faux->count())->toBe(0);
})->with([['google-rose-recette', true, true], ['inconnu', true, false], ['google-rose-recette', false, false]]);

it('ferme une session révoquée sur la copie dès la requête suivante', function () {
    $this->post('/connexion', ['courriel' => 'theo@recette.invalid', 'mot_de_passe' => $this->comptes['theo']['motDePasse']])->assertRedirectToRoute('compte');
    $this->get('/compte/acces')->assertSeeText('Centre');
    $jeton = new JetonDAcces(session('personne.acces'));
    app(Authentification::class)->deconnecter($jeton);
    $this->get('/compte/acces')->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
    Http::assertNothingSent();
});

it('récupère le mot de passe une seule fois, déconnecte les autres sessions et conserve le deuxième facteur', function () {
    Mail::fake();
    $auth = app(Authentification::class);
    $adresse = 'ada@recette.invalid';
    $ancien = $this->comptes['ada']['motDePasse'];
    $autre = $auth->connecter($adresse, $ancien);
    $this->get('/connexion/recuperation')->assertOk();
    $this->post('/connexion/recuperation', ['courriel' => 'absent@recette.invalid'])->assertRedirectToRoute('recuperation.edit');
    $message = session('statut');
    Mail::assertNothingQueued();
    $this->post('/connexion/recuperation', ['courriel' => $adresse])->assertSessionHas('statut', $message);
    $this->post('/connexion/recuperation', ['courriel' => $adresse])->assertSessionHas('statut', $message);
    Mail::assertQueued(CodeDeRecuperation::class, 1);
    $courrier = Mail::queued(CodeDeRecuperation::class)->first();
    expect($courrier->hasTo($adresse))->toBeTrue();
    $this->get('/connexion/nouveau-mot-de-passe')->assertOk()->assertDontSee($courrier->code);
    $mot = bin2hex(random_bytes(16));
    $formulaire = ['courriel' => $adresse, 'mot_de_passe' => $mot, 'mot_de_passe_confirmation' => $mot, 'code' => $courrier->code];
    $this->post('/connexion/nouveau-mot-de-passe', ['code' => str_repeat('0', 32)] + $formulaire)->assertSessionHasErrors('code');
    $this->post('/connexion/nouveau-mot-de-passe', $formulaire)->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
    $this->post('/connexion/nouveau-mot-de-passe', $formulaire)->assertSessionHasErrors('code');
    expect(fn () => $auth->identifier($autre->acces))->toThrow(SessionFermee::class);
    expect(fn () => $auth->connecter($adresse, $ancien))->toThrow(IdentifiantsRefuses::class);
    $this->post('/connexion', ['courriel' => $adresse, 'mot_de_passe' => $mot])->assertRedirectToRoute('compte');
    $this->get('/compte/appareils')->assertRedirectToRoute('connexion.code');
    $this->get('/connexion/code')->assertSee('quotidien')->assertSee('secours');
});

it('ne conserve aucun mot de passe ni code dans les anciennes valeurs', function () {
    $this->from('/connexion/nouveau-mot-de-passe')->post('/connexion/nouveau-mot-de-passe', [
        'courriel' => 'rose@recette.invalid', 'code' => bin2hex(random_bytes(16)),
        'mot_de_passe' => 'court', 'mot_de_passe_confirmation' => 'court',
    ])->assertSessionHasErrors('mot_de_passe');
    expect(session('_old_input'))->toBe(['courriel' => 'rose@recette.invalid']);
});

it('enrôle un appareil seulement après preuve et impose son code lors de la connexion suivante', function () {
    $form = ['courriel' => 'nina@recette.invalid', 'mot_de_passe' => $this->comptes['nina']['motDePasse']];
    $this->post('/connexion', $form);
    $this->get('/compte/appareils')->assertOk();
    $this->post('/compte/appareils/preparer', ['nom' => 'Principal'])->assertOk();
    $secret = session('appareil.secret');
    $this->post('/compte/appareils', ['code' => PileJetable::codeTotp($secret, -10)])->assertSessionHasErrors('code');
    $this->get('/compte/appareils')->assertDontSee('Principal');
    $this->post('/compte/appareils/preparer', ['nom' => 'Principal'])->assertOk();
    $secret = session('appareil.secret');
    $this->post('/compte/appareils', ['code' => PileJetable::codeTotp($secret)])->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
    $this->post('/connexion', $form);
    $this->get('/compte')->assertRedirectToRoute('connexion.code');
    $this->post('/connexion/code', ['code' => PileJetable::codeTotp($secret, 1)])->assertRedirectToRoute('compte');
    $this->get('/compte/appareils')->assertSeeText('Principal')->assertDontSee($secret);
});

it('remplace un appareil perdu depuis le secours sans descendre sous deux appareils admin', function () {
    $form = ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => $this->comptes['ada']['motDePasse']];
    $this->post('/connexion', $form);
    $page = $this->get('/connexion/code')->getContent();
    preg_match('/value="([^"]+)"[^>]*>\s*quotidien/', $page, $principal);
    preg_match('/value="([^"]+)"[^>]*>\s*secours/', $page, $secours);
    $this->post('/compte/appareils/preparer', ['nom' => 'Sans preuve'])->assertRedirectToRoute('connexion.code');
    $this->post('/connexion/code', ['facteur' => $secours[1], 'code' => PileJetable::codeTotp($this->comptes['ada']['totpSecours'])])->assertRedirectToRoute('compte');
    $this->delete('/compte/appareils', ['ancien' => $principal[1]])->assertSessionHasErrors('appareil');
    $this->post('/compte/appareils/preparer', ['nom' => 'Nouveau', 'ancien' => $principal[1]])->assertOk();
    $secret = session('appareil.secret');
    $this->post('/compte/appareils', ['code' => PileJetable::codeTotp($secret)])->assertRedirectToRoute('connexion');
    $this->post('/connexion', $form);
    $this->get('/connexion/code')->assertSeeText('Nouveau')->assertSeeText('secours')->assertDontSeeText('quotidien');
    $this->post('/connexion/code', ['facteur' => $principal[1], 'code' => PileJetable::codeTotp($this->comptes['ada']['totp'])])->assertSessionHasErrors('code');
});

it('retire un appareil secondaire et invalide toute autre session', function () {
    $auth = app(Authentification::class);
    $adresse = 'nina@recette.invalid';
    $mdp = $this->comptes['nina']['motDePasse'];
    $securite = app(SecuriteDuCompte::class);
    $totp = new Google2FA;
    $secret = $totp->generateSecretKey(32);
    $premiere = $auth->identifier($auth->connecter($adresse, $mdp)->acces);
    expect($securite->modifierAppareil($premiere, null, 'Personnel', $secret, 1))->toBeTrue();
    $deuxieme = $auth->identifier($auth->connecter($adresse, $mdp)->acces);
    $id = array_key_first($deuxieme->secondsFacteurs);
    $preuve = $auth->verifierLeCode($deuxieme, $id, PileJetable::codeTotp($secret, -1));
    expect($securite->modifierAppareil($auth->identifier($preuve->acces), null, 'Secours', $totp->generateSecretKey(32), 1))->toBeTrue();
    $autre = $auth->connecter($adresse, $mdp);
    $this->post('/connexion', ['courriel' => $adresse, 'mot_de_passe' => $mdp]);
    $this->post('/connexion/code', ['code' => PileJetable::codeTotp($secret), 'facteur' => $id])->assertRedirectToRoute('compte');
    $this->get('/compte/appareils')->assertOk()->assertSeeText('Retirer un appareil');
    $secondaire = array_search('Secours', auth()->user()->identite->secondsFacteurs, true);
    $this->delete('/compte/appareils', ['ancien' => $secondaire])->assertRedirectToRoute('connexion');
    expect(fn () => $auth->identifier($autre->acces))->toThrow(SessionFermee::class);
    expect($auth->identifier($auth->connecter($adresse, $mdp)->acces)->secondsFacteurs)->toBe([$id => 'Personnel']);
});
