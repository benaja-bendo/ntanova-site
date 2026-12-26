<?php

namespace App\Support\Demandes;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Ce que NTanova écrit pour refuser ou demander une précision : une seule règle, et une faute qui porte le nom du champ à l'écran. */
final class Motif
{
    public const REFUS = 'Motif du refus';

    public const QUESTION = 'Ta question';

    /** Ce qu'écrit une famille ou un étudiant, que l'on vouvoie. */
    public const REPONSE = 'Votre réponse à l’école';

    public const ACCORD = 'Motif destiné à l’école';

    public static function lire(?string $texte, string $libelle, string $champ = 'message', int $max = 500): string
    {
        // Le navigateur envoie deux caractères par retour à la ligne ; la personne n'en a tapé qu'un.
        $texte = Str::trim(str_replace(["\r\n", "\r"], "\n", (string) $texte));
        $longueur = mb_strlen($texte);
        if ($longueur > 0 && $longueur <= $max) {
            return $texte;
        }
        throw ValidationException::withMessages([$champ => $longueur === 0
            ? "« {$libelle} » est vide. Écris quelques mots, puis appuie de nouveau."
            : "« {$libelle} » est trop long : {$longueur} caractères, {$max} au plus."]);
    }

    /** @param array<string, mixed> $champs */
    public static function pour(string $geste, array $champs): string
    {
        return self::lire(is_string($champs['message'] ?? null) ? $champs['message'] : null, $geste === 'refuser' ? self::REFUS : self::QUESTION);
    }
}
