<?php

namespace App\Actions\Reprise;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Lit une ligne de `auth.users` (avec `profiles.display_name`) : qui est repris, et sous quelle forme.
 */
class CompteSupabase
{
    /** @return array<string,mixed> */
    public static function destination(object $ligne): array
    {
        return [
            'id' => $ligne->id,
            'name' => self::nom($ligne),
            'email' => self::adresse($ligne),
            'email_verified_at' => self::horodatage($ligne->email_confirmed_at),
            'google_subject' => $ligne->google_subject,
            'password' => self::motDePasse($ligne),
            'created_at' => self::horodatage($ligne->created_at),
            'updated_at' => self::horodatage($ligne->created_at),
        ];
    }

    public const NOM_PAR_DEFAUT = 'Sans nom';

    /**
     * Le motif pour lequel ce compte n'est pas repris, ou null s'il l'est. Un compte compte pour un seul
     * motif, le premier de cette liste.
     */
    public static function motifDeRefus(object $ligne, Carbon $maintenant): ?string
    {
        return match (true) {
            $ligne->deleted_at !== null => 'supprime',
            (bool) $ligne->is_anonymous => 'anonyme',
            self::adresse($ligne) === null => 'sans_email',
            $ligne->banned_until !== null && Carbon::parse($ligne->banned_until)->greaterThan($maintenant) => 'banni',
            blank($ligne->encrypted_password) && $ligne->google_subject !== null => null,
            blank($ligne->encrypted_password) => 'sans_mot_de_passe',
            self::motDePasse($ligne) === null => 'mot_de_passe_inconnu',
            default => null,
        };
    }

    /** L'adresse en minuscules, sans espaces autour ; null si le compte n'en a pas. */
    public static function adresse(object $ligne): ?string
    {
        $adresse = Str::lower(trim((string) $ligne->email));

        return $adresse === '' ? null : $adresse;
    }

    /**
     * Le hash bcrypt de GoTrue, sous la forme que PHP et Laravel écrivent : `$2a$` et `$2b$` deviennent `$2y$`
     * (même algorithme, même sel, même coût). Tout autre format n'est pas repris.
     */
    public static function motDePasse(object $ligne): ?string
    {
        if (preg_match('/^\$2[aby]\$(\d{2})\$([.\/A-Za-z0-9]{53})$/', (string) $ligne->encrypted_password, $morceaux) !== 1) {
            return null;
        }

        return '$2y$'.$morceaux[1].'$'.$morceaux[2];
    }

    public static function nom(object $ligne): string
    {
        $nom = trim((string) ($ligne->display_name ?? ''));

        return $nom === '' ? self::NOM_PAR_DEFAUT : Str::limit($nom, 255, '');
    }

    /** Un horodatage de la source (UTC), au format de la cible ; null reste null. */
    public static function horodatage(?string $valeur): ?string
    {
        return $valeur === null ? null : Carbon::parse($valeur)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
