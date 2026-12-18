<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Ce que Supabase Auth rend à la connexion ou au renouvellement : le jeton d'accès (une heure), le jeton de
 * renouvellement (à usage unique, rotation activée) et l'instant d'expiration du premier. Ni l'un ni l'autre ne
 * s'affiche : `__debugInfo` les masque.
 */
final readonly class SessionOuverte
{
    public function __construct(
        public JetonDAcces $acces,
        #[\SensitiveParameter] public string $renouvellement,
        public int $expireA,
    ) {}

    public function expireDansMoinsDe(int $secondes, int $maintenant): bool
    {
        return $this->expireA - $maintenant < $secondes;
    }

    /** @return array{acces: string, renouvellement: string, expireA: int} */
    public function __debugInfo(): array
    {
        return ['acces' => '[masqué]', 'renouvellement' => '[masqué]', 'expireA' => $this->expireA];
    }
}
