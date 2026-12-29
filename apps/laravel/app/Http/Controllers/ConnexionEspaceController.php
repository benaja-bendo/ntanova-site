<?php

namespace App\Http\Controllers;

use App\Actions\Identite\EchangeDeCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Socialite\Two\InvalidStateException;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ConnexionEspaceController extends Controller
{
    public function __construct(private EchangeDeCode $echange) {}

    /** Vérifie silencieusement la session sur l'hôte site : connecté → SSO direct ; sinon → porte d'entrée pro sur ecole. */
    public function espaceEcole(Request $requete): RedirectResponse
    {
        $compte = $requete->user();
        if ($compte !== null && $compte->hasVerifiedEmail() && $compte->closed_at === null) {
            return redirect()->away(route('ecole.connexion'));
        }

        return redirect()->away(route('ecole.bienvenue'));
    }

    public function autoriser(Request $requete, AuthorizationServer $serveur): RedirectResponse|Response
    {
        try {
            return $this->echange->autoriser($requete, $serveur);
        } catch (OAuthServerException|InvalidStateException|HttpException $erreur) {
            return $this->refuser($erreur);
        }
    }

    public function retour(Request $requete): RedirectResponse|Response
    {
        try {
            $espace = $requete->routeIs('ecole.retour') ? 'ecole' : 'relais';

            return $this->echange->terminer($requete, $espace);
        } catch (OAuthServerException|InvalidStateException|HttpException $erreur) {
            return $this->refuser($erreur);
        }
    }

    private function refuser(OAuthServerException|InvalidStateException|HttpException $erreur): Response
    {
        if ($erreur instanceof HttpException && $erreur->getStatusCode() !== 400) {
            throw $erreur;
        }

        return response()->view('espaces.recommencer', [], 400);
    }
}
