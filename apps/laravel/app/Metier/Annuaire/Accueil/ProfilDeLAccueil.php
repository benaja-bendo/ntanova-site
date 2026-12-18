<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Une situation de « S'orienter, à chaque étape » : le filtre de « Les écoles » qui lui répond et son nombre d'écoles. */
final readonly class ProfilDeLAccueil
{
    public function __construct(
        public string $titre,
        public string $detail,
        /** `niveau` ou `rythme`. */
        public string $filtre,
        /** `M,P`, `soir`. */
        public string $valeur,
        public int $total,
    ) {}

    public function compte(): string
    {
        return Compte::ecoles($this->total);
    }
}
