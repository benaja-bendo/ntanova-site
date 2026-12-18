<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\ConnexionGoogle;
use App\Metier\Acces\IdentifiantsRefuses;
use Exception;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class GoogleController extends Controller
{
    private function fournisseur(): GoogleProvider
    {
        abort_unless(config('ntanova.comptes.pilote') === 'laravel' && config('services.google.client_id') && config('services.google.client_secret'), 404);
        /** @var GoogleProvider $google */
        $google = Socialite::driver('google');

        return $google->setRequest(request())->enablePKCE();
    }

    public function create(): RedirectResponse
    {
        return $this->fournisseur()->redirect();
    }

    public function store(Request $request): RedirectResponse
    {
        $google = $this->fournisseur();
        // Une réponse OAuth ne doit jamais être réutilisée lors d'une seconde requête.
        Socialite::forgetDrivers();
        try {
            $personne = $google->user();
            $profil = $personne instanceof User ? $personne->getRaw() : [];
            $sujet = $profil['sub'] ?? null;
            if (! is_string($sujet) || $sujet === '' || ($profil['email_verified'] ?? false) !== true) {
                throw new IdentifiantsRefuses;
            }
        } catch (Exception) {
            // Les erreurs du fournisseur peuvent contenir le code ou les jetons Google.
            return redirect()->route('connexion')->withErrors(['courriel' => 'Impossible de vérifier ce compte Google.']);
        }
        try {
            $ouverte = app(ConnexionGoogle::class)->parGoogle($sujet);
        } catch (IdentifiantsRefuses) {
            return redirect()->route('connexion')->withErrors(['courriel' => 'Connexion Google impossible. Utilisez le compte Google déjà associé à NTanova.']);
        }
        (new SessionDeLaPersonne($request->session()))->ouvrir($ouverte);

        return redirect()->intended(route('compte'));
    }
}
