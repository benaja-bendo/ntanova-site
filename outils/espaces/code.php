<?php

use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

require __DIR__.'/contexte-fictif.php';

// Téléphone fictif en lecture seule. Pas de route de récupération de code dans l'application.
$admin = User::whereEmail('admin@exemple.test')->sole();
if (! $admin->two_factor_secret) {
    throw new LogicException('Activez la double vérification du compte de démonstration.');
}
echo app(Google2FA::class)->getCurrentOtp(decrypt($admin->two_factor_secret)).PHP_EOL;
