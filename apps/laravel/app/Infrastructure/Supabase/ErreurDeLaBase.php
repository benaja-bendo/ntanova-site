<?php

declare(strict_types=1);

namespace App\Infrastructure\Supabase;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Le refus d'une fonction de la base, tel que la Data API le rend : le statut HTTP, le code SQL (ou celui de
 * PostgREST, `PGRST…`) et le message de la base, en français et sans donnée de la personne. Le jeton n'y figure
 * jamais. Les interfaces du métier le traduisent dans leurs propres termes.
 */
final class ErreurDeLaBase extends RuntimeException
{
    private const array REFUS = ['42501', 'PGRST301', 'PGRST302', 'PGRST303'];

    private const array CONFLITS = ['23505', 'PT409', '40001', '40P01'];

    private const array INTROUVABLES = ['P0002', 'PT404', 'PGRST202', 'PGRST205'];

    private const array INVALIDES = ['22023', '22P02', '23502', '23514', 'PGRST102'];

    public function __construct(
        public readonly string $fonction,
        public readonly int $statutHttp,
        public readonly string $codeSql,
        string $message,
    ) {
        parent::__construct("{$fonction} : {$message}");
    }

    public static function depuis(string $fonction, Response $reponse): self
    {
        $corps = $reponse->json();
        $code = is_array($corps) && is_string($corps['code'] ?? null) ? $corps['code'] : '';
        $message = is_array($corps) && is_string($corps['message'] ?? null) ? $corps['message'] : 'réponse illisible';

        return new self($fonction, $reponse->status(), $code, $message);
    }

    public static function indisponible(string $fonction): self
    {
        return new self($fonction, 0, 'indisponible', 'la base ne répond pas');
    }

    public function estUnRefus(): bool
    {
        return in_array($this->codeSql, self::REFUS, true) || in_array($this->statutHttp, [401, 403], true);
    }

    public function estUnConflit(): bool
    {
        return in_array($this->codeSql, self::CONFLITS, true);
    }

    public function estIntrouvable(): bool
    {
        return in_array($this->codeSql, self::INTROUVABLES, true);
    }

    public function estInvalide(): bool
    {
        return in_array($this->codeSql, self::INVALIDES, true);
    }

    public function estIndisponible(): bool
    {
        return $this->codeSql === 'indisponible';
    }
}
