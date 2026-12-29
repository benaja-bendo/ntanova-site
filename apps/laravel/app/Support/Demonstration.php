<?php

namespace App\Support;

/** Ce qu’un site d’essai doit dire à la personne avant qu’elle écrive quelque chose. */
final class Demonstration
{
    /** Des données fictives : simulation sur ce Mac, ou site d’essai déclaré par son réglage. */
    public static function active(): bool
    {
        return self::locale() || config('espaces.demonstration');
    }

    public static function locale(): bool
    {
        return config('espaces.simulation') || (app()->isLocal() && ! config('annuaire.indexable'));
    }

    /** Les simulations conservent leur parcours fictif. Un vrai compte doit pouvoir être confirmé. */
    public static function adresseConfirmable(): bool
    {
        return config('app.env') !== 'production' || self::active() || self::courrielsPartent();
    }

    /** Aucun écran ne promet un e-mail que ce serveur garde pour lui. */
    public static function courrielsPartent(): bool
    {
        $envoi = config('mail.mailers.'.config('mail.default').'.transport');

        return config('espaces.simulation') || ! in_array($envoi, [null, 'array', 'log'], true);
    }
}
