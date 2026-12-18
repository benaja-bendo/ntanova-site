<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Le service d'identité (Supabase Auth pendant la coexistence), vu par l'application. */
interface Authentification
{
    /** @throws IdentifiantsRefuses|ServiceDIdentiteIndisponible */
    public function connecter(string $courriel, #[\SensitiveParameter] string $motDePasse): SessionOuverte;

    /** @throws SessionFermee|ServiceDIdentiteIndisponible */
    public function renouveler(#[\SensitiveParameter] string $renouvellement): SessionOuverte;

    /**
     * Demande au service d'identité si la session vit encore (déconnexion, compte supprimé), puis relit le profil.
     *
     * @throws SessionFermee|ProfilAbsent|ServiceDIdentiteIndisponible
     */
    public function identifier(JetonDAcces $jeton): Identite;

    /**
     * Le second facteur (code TOTP) d'une identité déjà confirmée, sur l'un de ses facteurs vérifiés : la même session,
     * portée au niveau `aal2`. Un facteur qui n'est pas le sien est refusé sans rien demander au service.
     *
     * @throws CodeRefuse|SessionFermee|ServiceDIdentiteIndisponible
     */
    public function verifierLeCode(Identite $identite, string $facteur, string $code): SessionOuverte;

    /** Ferme cette session chez le service d'identité ; sans effet si elle l'est déjà. */
    public function deconnecter(JetonDAcces $jeton): void;
}
