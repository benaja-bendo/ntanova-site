<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Proposer les horaires d'un site depuis un mandat, retirer sa proposition, répondre à NTanova. La base retrouve la personne dans sa session, contrôle le mandat
 * vivant à chaque appel, écrit la proposition et son journal dans la même transaction. Rien ici ne modifie la fiche.
 */
interface HorairesProposes
{
    /**
     * @return list<SiteProposable>
     *
     * @throws SessionFermee
     */
    public function sites(Identite $identite): array;

    /**
     * Null : ce site n'est pas dans les accès de la personne (ou n'existe pas, ou est retiré), sans en dire plus.
     *
     * @throws SessionFermee
     */
    public function duSite(Identite $identite, string $site): ?HorairesDUnSite;

    public function proposer(Identite $identite, EnvoiDHoraires $envoi): ReponseAuxHoraires;

    /** La base relit session, facteur, auteur, site, rubrique, version et mandat, même pour un retrait déjà fait. */
    public function retirer(Identite $identite, RetraitDHoraires $retrait): ReponseAuRetrait;

    /**
     * La base relit session, facteur, mandat sur le site, proposition, rubrique, version, état et identifiant de réponse,
     * même pour une réponse déjà reçue. Toute personne au mandat actif sur le site répond au nom de l'école.
     */
    public function repondre(Identite $identite, ReponseDeLEcole $reponse): IssueDeLaReponse;
}
