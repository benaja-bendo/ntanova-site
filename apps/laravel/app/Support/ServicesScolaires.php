<?php

namespace App\Support;

class ServicesScolaires
{
    /** Aucun essai ne s'ouvre en ligne. L'activation du socle n'ouvre aucun des trois services associés. */
    public static function actif(string $service = 'etudiant'): bool
    {
        return app()->environment(['local', 'testing']) && config('scolarite.fictif') === true
            && config('scolarite.etudiant') === true
            && in_array($service, ['etudiant', 'professeur', 'archives', 'famille'], true)
            && config('scolarite.'.$service) === true;
    }

    public static function exiger(string $service = 'etudiant'): void
    {
        abort_unless(self::actif($service), 404);
    }
}
