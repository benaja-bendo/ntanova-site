<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Le rôle d'un mandat ou d'une invitation d'école (`public.role_ecole`), dit comme l'espace Astro. */
enum RoleDEcole: string
{
    case Responsable = 'responsable';
    case TientLaPage = 'tient_la_page';

    public function libelle(): string
    {
        return match ($this) {
            self::Responsable => 'Responsable',
            self::TientLaPage => 'Tient la page',
        };
    }

    public static function libelleDe(string $role): string
    {
        return self::tryFrom($role)?->libelle() ?? $role;
    }
}
