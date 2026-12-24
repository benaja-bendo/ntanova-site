<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DatesScolaires
{
    public const FUTUR = 'La date de vérification ne peut pas être dans le futur.';

    /** La date du jour au Congo : entre minuit et une heure, l’heure universelle est encore à la veille. */
    public static function aujourdhui(): string
    {
        return now('Africa/Brazzaville')->toDateString();
    }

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
