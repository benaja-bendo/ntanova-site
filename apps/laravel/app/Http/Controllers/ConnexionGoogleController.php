<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\GoogleLocal;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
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
        abort_unless(config('services.google.enabled'), 404);

        return Socialite::driver('google');
    }

    public function depart(): RedirectResponse
    {

        return $this->fournisseur()->redirect();
    }

    public function retour(Request $request): RedirectResponse
    {
        try {
            $identite = $this->fournisseur()->user();
        } catch (InvalidStateException|GuzzleException) {
            return $this->refus();
        }

        if (! $identite instanceof Identite || ($identite->getRaw()['email_verified'] ?? false) !== true
            || ! is_string($identite->getRaw()['sub'] ?? null) || blank($identite->getId())
            || $identite->getRaw()['sub'] !== $identite->getId() || ! is_string($identite->getEmail())) {
            return $this->refus();
        }

        $compte = User::query()->where('google_subject', $identite->getId())
            ->whereNotNull('email_verified_at')->where('email', Str::lower(trim($identite->getEmail())))->first();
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

    private function refus(): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => 'Connexion Google impossible. Vérifiez le compte choisi ou demandez de l’aide.']);
    }
}
