<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use RuntimeException;

final class ServiceDIdentiteIndisponible extends RuntimeException
{
    public function __construct(string $message = 'Le service de connexion ne répond pas.')
    {
        parent::__construct($message);
    }
}
