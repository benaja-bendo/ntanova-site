<?php

declare(strict_types=1);

namespace App\Infrastructure\Supabase;

use App\Metier\Acces\AccesConstates;
use App\Metier\Acces\Identite;
use App\Metier\Acces\RelectureDesAcces;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use App\Metier\Acces\SessionFermee;

/**
 * Les accès relus par les fonctions de la base, avec le jeton de la personne : `mon_acces_admin()`,
 * `est_relais_actif()` et `my_school_memberships()`. Trois appels, sur la seule page qui les montre.
 */
final readonly class AccesParLaBase implements RelectureDesAcces
{
    public function __construct(private DataApi $donnees) {}

    public function pour(Identite $identite): AccesConstates
    {
        try {
            $admin = $this->donnees->appeler('mon_acces_admin', [], $identite->jeton);
            $relais = $this->donnees->appeler('est_relais_actif', [], $identite->jeton);
            $mandats = $this->donnees->appeler('my_school_memberships', [], $identite->jeton);
        } catch (ErreurDeLaBase $e) {
            throw $e->estUnRefus() ? new SessionFermee : new ServiceDIdentiteIndisponible;
        }

        return AccesConstates::depuisLaBase($admin, $relais, $mandats);
    }
}
