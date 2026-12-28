<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\CompteGoogle;
use App\Actions\Fortify\GoogleLocal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as Identite;
use Symfony\Component\HttpFoundation\RedirectResponse;

class ConnexionGoogleController extends Controller
{
    private function fournisseur(): Provider
    {
        if (config('espaces.simulation')) {
            return app(GoogleLocal::class);
        }
        abort_unless(CompteGoogle::disponible(), 404);

        $google = Socialite::driver('google');
        if ($google instanceof GoogleProvider) {
            $google->setScopes(['openid', 'email'])->enablePKCE();
        }

        return $google;
    }

    public function depart(): RedirectResponse
    {
        return $this->fournisseur()->redirect();
    }

    public function retour(Request $request, CompteGoogle $comptes): RedirectResponse
    {
        $fournisseur = $this->fournisseur();
        // Annulé chez Google : rien à échanger. La page demandée avant la connexion reste en mémoire.
        if ($request->filled('error')) {
            $request->session()->forget(['state', 'code_verifier']);

            return $this->refus('Connexion Google annulée. Vous pouvez réessayer ou utiliser votre adresse e-mail.');
        }
        try {
            $identite = $fournisseur->user();
        } catch (InvalidStateException|GuzzleException) {
            $request->session()->forget(['state', 'code_verifier']);

            return $this->refus();
        }

        $compte = $identite instanceof Identite ? $comptes->retrouver($identite) : null;
        if (! $compte) {
            return $this->refus();
        }

        $request->session()->forget(['login', 'auth.password_confirmed_at']);
        $request->session()->regenerate(true);
        if ($compte->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $compte->id, 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($compte);

            return redirect()->route('two-factor.login');
        }

        Auth::login($compte);

        return redirect()->intended(route('mon-compte'));
    }

    /** Le même message pour un compte inconnu, une adresse différente ou une preuve incomplète : il n’apprend rien sur les comptes. */
    private function refus(string $motif = 'Connexion Google impossible. Utilisez votre adresse e-mail et votre mot de passe, ou un autre compte Google.'): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['google' => $motif]);
    }
}
