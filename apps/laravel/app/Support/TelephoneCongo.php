<?php

namespace App\Support;

/**
 * Normalisation stricte des numéros de téléphone pour la République du Congo (+242)
 * et les numéros internationaux admis. Ne fusionne jamais deux numéros différents par ressemblance.
 */
final class TelephoneCongo
{
    public static function normaliser(?string $brut): ?string
    {
        if ($brut === null) {
            return null;
        }

        $propre = trim($brut);
        if ($propre === '') {
            return null;
        }

        $chiffres = preg_replace('/[\s.\-\/\(\)]+/u', '', $propre);
        if (! is_string($chiffres) || $chiffres === '') {
            return null;
        }

        if (str_starts_with($chiffres, '+')) {
            $chiffres = substr($chiffres, 1);
        } elseif (str_starts_with($chiffres, '00')) {
            $chiffres = substr($chiffres, 2);
        }

        if (! ctype_digit($chiffres)) {
            return null;
        }

        // Format local congolais à 9 chiffres (mobile 04/05/06 ou fixe 22) -> préfixe +242
        if (preg_match('/^(?:0[456]|22)[0-9]{7}$/D', $chiffres) === 1) {
            return '242'.$chiffres;
        }

        // Format international Congo (242 + 9 chiffres) ou autre international (8 à 15 chiffres)
        if (preg_match('/^(?:242[0-9]{9}|(?!242)[1-9][0-9]{7,14})$/D', $chiffres) === 1) {
            return $chiffres;
        }

        return null;
    }

    /** « +242 06 000 00 10 ». Un numéro étranger garde ses chiffres ; un texte qui n'est pas un numéro ne rend rien. */
    public static function lisible(?string $brut): ?string
    {
        $numero = self::normaliser($brut);

        return $numero === null ? null : '+'.preg_replace('/^242(\d{2})(\d{3})(\d{2})(\d{2})$/D', '242 $1 $2 $3 $4', $numero);
    }

    public static function memesNumeros(?string $a, ?string $b): bool
    {
        $na = self::normaliser($a);
        $nb = self::normaliser($b);

        return $na !== null && $nb !== null && $na === $nb;
    }

    /**
     * Détecte si un numéro normalisé apparaît dans un texte libre (avec séparateurs ou sans indicatif 242).
     */
    public static function detecterDansTexte(?string $texte, string $numeroNormalise): bool
    {
        if ($texte === null || trim($texte) === '') {
            return false;
        }

        $cible = self::normaliser($numeroNormalise);
        if ($cible === null) {
            return false;
        }

        if (preg_match_all('/(?:\+|00)?\d[\d\s.\-\/\(\)]{7,20}\d/u', $texte, $matches) > 0) {
            foreach ($matches[0] as $candidat) {
                if (self::memesNumeros($candidat, $cible)) {
                    return true;
                }
            }
        }

        return false;
    }
}
