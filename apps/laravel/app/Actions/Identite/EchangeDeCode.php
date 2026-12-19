<?php

namespace App\Actions\Identite;

use App\Models\User;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\User as Titulaire;
use League\OAuth2\Server\AuthorizationServer;

/** Socialite gère state et le vérificateur PKCE, Passport délivre le code et contrôle son échange. */
final class EchangeDeCode
{
    public function __construct(private ConnexionNavigateur $connexions) {}

    /** Ne conserver que les destinations GET résolues sur l'hôte, jamais une URL fournie au retour. */
    public function commencer(Request $requete, string $espace): RedirectResponse
    {
        $destination = $requete->getRequestUri();
        abort_unless($requete->isMethod('GET') && preg_match('~^/(?![/\\\\])~', rawurldecode($destination)), 400);

        $client = ClientEspace::pour($requete, $espace);
        $depart = $client->redirect();
        parse_str((string) parse_url($depart->getTargetUrl(), PHP_URL_QUERY), $parametres);
        $session = $requete->session();
        $etat = $session->pull('state');
        $cle = hash('sha256', $etat);
        $attentes = array_slice($session->get('attentes', []), -4, null, true);
        $attentes[$cle] = ['state' => $etat, 'code_verifier' => $session->pull('code_verifier'), 'destination' => $destination];
        $session->put('attentes', $attentes);
        // Une visite sans compte ouvre une demande : retirer celles qui ne peuvent plus aboutir.
        DB::table('browser_authorizations')->where('expires_at', '<=', now())->delete();
        DB::table('browser_authorizations')->insert([
            'state_hash' => $cle, 'client_id' => $client->client->getKey(),
            'challenge' => $parametres['code_challenge'], 'expires_at' => now()->addMinutes(15),
        ]);

        return $depart;
    }

    /** Autoriser exclusivement les clients internes inscrits et l'unique portée de connexion. */
    public function autoriser(Request $requete, AuthorizationServer $serveur): RedirectResponse
    {
        $parametres = $this->parametres($requete, ['client_id', 'redirect_uri', 'scope', 'response_type', 'state', 'code_challenge', 'code_challenge_method']);
        abort_unless($parametres['scope'] === 'connexion' && $parametres['response_type'] === 'code'
            && $parametres['code_challenge_method'] === 'S256'
            && in_array($parametres['redirect_uri'], [route('ecole.retour'), route('relais.retour')], true), 400);
        $espace = $parametres['redirect_uri'] === route('ecole.retour') ? 'ecole' : 'relais';
        $client = ClientEspace::pour($requete, $espace);
        abort_unless($parametres['client_id'] === $client->client->getKey(), 400);

        return DB::transaction(function () use ($requete, $parametres, $serveur): RedirectResponse {
            $cle = hash('sha256', $parametres['state']);
            $attente = DB::table('browser_authorizations')->where('state_hash', $cle)
                ->where('client_id', $parametres['client_id'])->where('challenge', $parametres['code_challenge'])
                ->whereNull('connection_id')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($attente !== null, 400);

            $demande = (new ServerRequest('GET', route('connexion.autoriser')))->withQueryParams($parametres);
            $autorisation = $serveur->validateAuthorizationRequest($demande);
            $autorisation->setUser(new Titulaire($requete->user()->getKey()));
            $autorisation->setAuthorizationApproved(true);
            $retour = $serveur->completeAuthorizationRequest($autorisation, new Response)->getHeaderLine('Location');
            parse_str((string) parse_url($retour, PHP_URL_QUERY), $reponse);
            abort_unless(str_starts_with($retour, $parametres['redirect_uri'].'?')
                && ($reponse['state'] ?? null) === $parametres['state'] && isset($reponse['code']), 400);

            DB::table('browser_authorizations')->where('state_hash', $cle)->update([
                'connection_id' => $requete->session()->get('connexion.id'),
                'code_hash' => hash('sha256', $reponse['code']), 'expires_at' => now()->addMinute(),
            ]);

            return redirect()->away($retour);
        });
    }

    public function terminer(Request $requete, string $espace): RedirectResponse
    {
        $parametres = $this->parametres($requete, ['state', 'code']);
        $cle = hash('sha256', $parametres['state']);
        $session = $requete->session();
        $attente = $session->pull('attentes.'.$cle);
        abort_unless(is_array($attente) && ! $requete->user(), 400);
        $client = ClientEspace::pour($requete, $espace);

        // Le verrou évite deux échanges concurrents avant la révocation par Passport.
        [$connexion, $compte] = DB::transaction(function () use ($cle, $parametres, $client, $session, $attente): array {
            $accord = DB::table('browser_authorizations')->where('state_hash', $cle)
                ->where('client_id', $client->client->getKey())->where('code_hash', hash('sha256', $parametres['code']))
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($accord && $accord->connection_id, 400);

            $session->put(['state' => $attente['state'], 'code_verifier' => $attente['code_verifier']]);
            $titulaire = $client->user();
            $compte = User::query()->whereNotNull('email_verified_at')->find($titulaire->getId());
            abort_unless($compte && $this->connexions->valide($compte, $accord->connection_id), 400);
            DB::table('browser_authorizations')->where('state_hash', $cle)->delete();

            return [$accord->connection_id, $compte];
        });

        $session->invalidate();
        $session->regenerateToken();
        Auth::login($compte);
        $this->connexions->lier($requete, $connexion);

        return redirect()->to($requete->getSchemeAndHttpHost().$attente['destination']);
    }

    /** @param list<string> $cles
     * @return array<string,string>
     */
    private function parametres(Request $requete, array $cles): array
    {
        $valeurs = $requete->query();
        abort_unless(count($valeurs) === count($cles) && count(explode('&', (string) $requete->server('QUERY_STRING'))) === count($cles), 400);
        foreach ($cles as $cle) {
            abort_unless(is_string($valeurs[$cle] ?? null) && $valeurs[$cle] !== '', 400);
        }

        return $valeurs;
    }
}
