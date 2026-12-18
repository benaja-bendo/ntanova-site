<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use LogicException;

/**
 * Un modèle lu dans une projection publique : Laravel ne l'écrit jamais. Le rôle de lecture le refuse déjà dans la base ;
 * ce refus arrive avant toute requête, avec un message clair.
 */
trait LectureSeule
{
    protected static function bootLectureSeule(): void
    {
        static::saving(fn () => throw new LogicException('Les projections publiques se lisent : elles ne s’écrivent pas depuis Laravel.'));
        static::deleting(fn () => throw new LogicException('Les projections publiques se lisent : elles ne s’effacent pas depuis Laravel.'));
    }
}
