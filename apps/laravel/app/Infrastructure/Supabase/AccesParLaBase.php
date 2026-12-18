<?php

declare(strict_types=1);

namespace App\Infrastructure\Supabase;

use App\Metier\Acces\AccesConstates;
use App\Metier\Acces\Identite;
use App\Metier\Acces\MandatConstate;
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
        $admin = is_array($admin) ? $admin : [];

        return new AccesConstates(
            administrateur: ($admin['administrateur'] ?? false) === true,
            administrationOuverte: ($admin['acces'] ?? false) === true,
            secondFacteurExigePourLAdministration: ($admin['aal2_exige'] ?? true) === true,
            relaisActif: $relais === true,
            mandats: array_values(array_map(
                fn (array $m) => new MandatConstate(
                    ecole: is_string($m['institution_name'] ?? null) ? $m['institution_name'] : '',
                    site: is_string($m['campus_name'] ?? null) ? $m['campus_name'] : null,
                    role: is_string($m['role'] ?? null) ? $m['role'] : '',
                    statut: is_string($m['status'] ?? null) ? $m['status'] : '',
                ),
                array_filter(is_array($mandats) ? $mandats : [], is_array(...)),
            )),
        );
    }
}
