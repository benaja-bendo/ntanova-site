<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use RuntimeException;

final class IdentifiantsRefuses extends RuntimeException
{
    public function __construct(string $message = 'L’adresse ou le mot de passe ne correspond à aucun compte.')
    {
        parent::__construct($message);
    }
}
