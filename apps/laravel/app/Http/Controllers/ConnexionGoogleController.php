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
        $fournisseur = $this->fournisseur();
        // Annulé chez Google : rien à échanger. La page demandée avant la connexion reste en mémoire.
        if ($request->filled('error')) {
            $request->session()->forget('state');

            return $this->refus('Connexion Google annulée. Vous pouvez réessayer ou utiliser votre adresse e-mail.');
        }
        try {
            $identite = $fournisseur->user();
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

    /** Le même message pour un compte inconnu, une adresse différente ou une preuve incomplète : il n’apprend rien sur les comptes. */
    private function refus(string $motif = 'Connexion Google impossible. Utilisez votre adresse e-mail et votre mot de passe, ou un autre compte Google.'): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['google' => $motif]);
    }
}
