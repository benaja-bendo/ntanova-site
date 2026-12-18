<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use RuntimeException;

final class ProfilAbsent extends RuntimeException
{
    public function __construct(string $message = 'Ce compte n’a pas de profil NTanova.')
    {
        parent::__construct($message);
    }
}
