<?php

namespace App\Enums;

enum PermissionEcole: string
{
    case ConsulterPage = 'page.consulter';
    case ProposerSite = 'page.proposer';
    case ProposerCommun = 'etablissement.proposer';
    case AffecterProfesseur = 'enseignement.affecter';
    case PreparerDossier = 'dossier.preparer';
    case DeciderLien = 'dossier.decider';
    case GererArchives = 'dossier.archives';
    case GererDocuments = 'dossier.documents';
    case AutoriserFrais = 'frais.autoriser';
    case AutoriserTelephone = 'telephone.autoriser';
    case InviterGestionnaire = 'page.inviter';
    case RepondreQuestions = 'questions.repondre';

    /** @return list<RoleEcole> */
    public function roles(): array
    {
        return match ($this) {
            self::ConsulterPage, self::ProposerSite => [RoleEcole::Directeur, RoleEcole::ResponsableDePage, RoleEcole::GestionnaireDePage],
            self::ProposerCommun => [RoleEcole::Directeur, RoleEcole::ResponsableDePage],
            self::AffecterProfesseur,self::PreparerDossier,self::DeciderLien,self::GererDocuments,self::GererArchives,
            self::AutoriserFrais, self::AutoriserTelephone, self::InviterGestionnaire, self::RepondreQuestions => [RoleEcole::Directeur],
        };
    }
}
