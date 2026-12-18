<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Acces\ServiceDIdentiteIndisponible;
use PDO;
use PDOException;

final class BaseComptes
{
    private ?PDO $base = null;

    public function __construct(#[\SensitiveParameter] private readonly string $motDePasseBase, private readonly int $port = 56622) {}

    public function connexion(): PDO
    {
        if ($this->motDePasseBase === '' || ! in_array($this->port, [56622, 56632], true)) {
            throw new ServiceDIdentiteIndisponible;
        }

        return $this->base ??= new PDO("pgsql:host=127.0.0.1;port={$this->port};dbname=comptes_laravel;connect_timeout=3", 'ntanova_comptes', $this->motDePasseBase);
    }

    /**
     * PDO directement pour que les paramètres sensibles ne passent jamais dans les événements SQL de Laravel.
     *
     * @param  list<string|int|null>  $valeurs
     * @return array<string,mixed>
     */
    public function ligne(string $sql, #[\SensitiveParameter] array $valeurs): array
    {
        try {
            $requete = $this->connexion()->prepare($sql);
            $requete->execute($valeurs);
            /** @var array<string,mixed>|false $ligne */
            $ligne = $requete->fetch(PDO::FETCH_ASSOC);

            return $ligne === false ? [] : $ligne;
        } catch (PDOException) {
            throw new ServiceDIdentiteIndisponible;
        }
    }
}
