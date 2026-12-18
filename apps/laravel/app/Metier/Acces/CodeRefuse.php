<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use RuntimeException;

final class CodeRefuse extends RuntimeException
{
    public function __construct(string $message = 'Ce code n’est pas le bon, ou il a expiré.')
    {
        parent::__construct($message);
    }
}
