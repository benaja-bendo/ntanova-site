<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use RuntimeException;

final class SessionFermee extends RuntimeException
{
    public function __construct(string $message = 'La session est fermée : expirée, déconnectée ailleurs ou compte supprimé.')
    {
        parent::__construct($message);
    }
}
