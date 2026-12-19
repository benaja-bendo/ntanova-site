<?php

namespace App\Listeners;

use App\Http\Middleware\ExigerAdministration;
use Illuminate\Auth\Events\Logout;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

class PoserPreuveSecondFacteur
{
    /**
     * Garde dans la session la preuve d’un second facteur réussi, liée au compte
     * (code TOTP ou code de secours au défi, ou code qui vient d’activer le TOTP).
     * Une déconnexion l’efface.
     */
    public function handle(ValidTwoFactorAuthenticationCodeProvided|TwoFactorAuthenticationConfirmed|Logout $event): void
    {
        if ($event instanceof Logout) {
            session()->forget(ExigerAdministration::CLE_SESSION);

            return;
        }

        session()->put(ExigerAdministration::CLE_SESSION, [
            'compte' => $event->user->getAuthIdentifier(),
            'a' => now()->getTimestamp(),
            'appareil' => request()->filled('recovery_code') ? 'code' : (session()->pull('defi_secours', false) ? 'secours' : 'principal'),
            'version' => $event->user->authVersion(),
        ]);
    }
}
