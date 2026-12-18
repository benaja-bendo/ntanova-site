<?php

declare(strict_types=1);

use App\Metier\Acces\Authentification;
use App\Metier\Acces\JetonDAcces;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Tests\Support\PileJetable;

beforeEach(function () {
    if (env('NTANOVA_RECETTE_AUTONOME') !== 'oui') {
        $this->markTestSkipped('Copie portable absente.');
    }
    $fictifs = json_decode(file_get_contents('/tmp/ntanova-laravel-autonome/recette.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->comptes = array_column($fictifs['comptes'], null, 'cle');
    config(['ntanova.comptes.pilote' => 'laravel', 'services.google.client_id' => 'recette', 'services.google.client_secret' => 'recette']);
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
    $this->get('/compte/acces')->assertSeeText('Fermée tant que')->assertDontSeeText('Ouverte');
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
    $retour->assertRedirectToRoute('compte');
    $this->get('/compte/acces')->assertSeeText('Ouverte');
    $this->post('/deconnexion');
    $connexion();
    $this->post('/connexion/code', $preuve)->assertSessionHasErrors('code');
    $this->get('/compte/acces')->assertDontSeeText('Ouverte');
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
