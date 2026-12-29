<?php

namespace App\Listeners;

use App\Http\Middleware\ExigerAdministration;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

class PoserPreuveSecondFacteur
{
    /**
     * Garde dans la session la preuve d’identité, liée au compte : le second facteur
     * réussi (code TOTP ou code de secours au défi, ou code qui vient d’activer le TOTP),
     * ou la connexion elle-même quand la double vérification n’est pas activée.
     * Une déconnexion l’efface.
     */
    public function handle(Login|ValidTwoFactorAuthenticationCodeProvided|TwoFactorAuthenticationConfirmed|Logout $event): void
    {
        if ($event instanceof Logout) {
            session()->forget(ExigerAdministration::CLE_SESSION);

            return;
        }

        if ($event instanceof Login) {
            // Un rappel par le cookie « Rester connecté » n’est pas une connexion.
            if ($event->guard === 'web' && $event->user instanceof User
                && ! $event->user->hasEnabledTwoFactorAuthentication() && ! Auth::guard('web')->viaRemember()) {
                $this->poser($event->user);
            }

            return;
        }

        $this->poser($event->user, request()->filled('recovery_code') ? 'code' : (session()->pull('defi_secours', false) ? 'secours' : 'principal'));
    }

    private function poser(User $compte, ?string $appareil = null): void
    {
        session()->put(ExigerAdministration::CLE_SESSION, [
            'compte' => $compte->getAuthIdentifier(),
            'a' => now()->getTimestamp(),
            'appareil' => $appareil,
            'version' => $compte->authVersion(),
        ]);
    }
}
