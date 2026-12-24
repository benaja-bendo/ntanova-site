<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Un réglage du compte redemande le mot de passe. Une session laissée ouverte ne permet pas de le deviner. */
trait MotDePasseActuel
{
    private const ESSAIS = 5;

    /** @return list<string|Closure> */
    protected function motDePasseActuel(User $user): array
    {
        return ['bail', 'required', 'string', function (string $champ, mixed $saisi, Closure $refuser) use ($user): void {
            $cle = 'mot-de-passe-actuel:'.$user->id;
            if (RateLimiter::tooManyAttempts($cle, self::ESSAIS)) {
                $refuser('Trop d’essais. Attendez une minute, puis réessayez.');
            } elseif ($user->password === null || ! Hash::check($saisi, $user->password)) {
                RateLimiter::hit($cle);
                $refuser('Ce n’est pas votre mot de passe actuel. Vérifiez les majuscules, puis réessayez.');
            } else {
                RateLimiter::clear($cle);
            }
        }];
    }
}
