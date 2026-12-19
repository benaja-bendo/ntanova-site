<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Fortify\Http\Requests\VerifyEmailRequest;

/** Fortify garde le contrôle de signature, d'expiration et l'événement Verified. */
class VerifierAdresse extends VerifyEmailRequest
{
    public static function lien(User $compte): string
    {
        $expiration = now()->addMinutes(config('auth.verification.expire', 60));
        $reference = Str::random(48);
        Cache::put('verification.'.$reference, self::destinataire($compte), $expiration);

        return URL::temporarySignedRoute('verification.verify', $expiration, ['id' => $reference, 'hash' => 'confirmer']);
    }

    public function authorize(): bool
    {
        if ($this->route('hash') !== 'confirmer') {
            // Les courriers signés avant la transition restent valables jusqu'à leur échéance.
            return parent::authorize();
        }

        $cle = 'verification.'.$this->route('id');
        if (Cache::get($cle) !== self::destinataire($this->user())) {
            return false;
        }
        Cache::forget($cle);

        return true;
    }

    private static function destinataire(User $compte): string
    {
        return hash('sha256', $compte->getKey().'|'.$compte->getEmailForVerification());
    }
}
