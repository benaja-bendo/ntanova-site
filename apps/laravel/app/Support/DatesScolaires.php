<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DatesScolaires
{
    /** La date de fin désigne le premier jour sans accès, à minuit au Congo. */
    public static function aMinuit(string $date): Carbon
    {
        return Carbon::parse($date, 'Africa/Brazzaville')->utc();
    }

    /** La direction dont le départ est daté ne laisse aucune invitation ouverte au-delà. */
    public static function limiteInvitation(string $date, Carbon $fin, ?Carbon $depart = null): Carbon
    {
        $limite = self::aMinuit($date);
        if (! $limite->isFuture() || $limite->gt($fin)) {
            throw ValidationException::withMessages(['repondre_avant' => 'Indiquez une date future au plus tard à la fin de l’accès prévu.']);
        }

        return $depart?->lt($limite) ? $depart : $limite;
    }
}
