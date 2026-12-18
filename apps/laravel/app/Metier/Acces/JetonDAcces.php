<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use InvalidArgumentException;
use LogicException;

/**
 * Le jeton d'accès de la personne connectée, délivré par Supabase Auth : la base y lit qui agit (`current_user_id()`)
 * et contrôle elle-même ses droits. Il voyage tel quel jusqu'à la base, jamais ailleurs : ni dans le HTML, ni dans
 * une adresse, ni dans un journal. Un affichage de débogage le masque et il ne se sérialise pas (une file d'attente
 * ou un cache le garderait au-delà de la requête).
 */
final readonly class JetonDAcces
{
    public function __construct(#[\SensitiveParameter] private string $valeur)
    {
        if (trim($valeur) === '' || preg_match('/\s/', $valeur) === 1) {
            throw new InvalidArgumentException('Jeton d’accès vide ou illisible.');
        }
    }

    public function valeur(): string
    {
        return $this->valeur;
    }

    /** @return array{valeur: string} */
    public function __debugInfo(): array
    {
        return ['valeur' => '[masqué]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Un jeton d’accès ne se sérialise pas.');
    }
}
