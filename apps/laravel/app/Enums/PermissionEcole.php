<?php

namespace App\Enums;

enum PermissionEcole: string
{
    case ConsulterPage = 'page.consulter';
    case ProposerSite = 'page.proposer';
    case ProposerCommun = 'etablissement.proposer';
    case AutoriserFrais = 'frais.autoriser';
    case AutoriserTelephone = 'telephone.autoriser';
    case InviterGestionnaire = 'page.inviter';

    /** @return list<RoleEcole> */
    public function roles(): array
    {
        return match ($this) {
            self::ConsulterPage, self::ProposerSite => [RoleEcole::Directeur, RoleEcole::ResponsableDePage, RoleEcole::GestionnaireDePage],
            self::ProposerCommun => [RoleEcole::Directeur, RoleEcole::ResponsableDePage],
            self::AutoriserFrais, self::AutoriserTelephone, self::InviterGestionnaire => [RoleEcole::Directeur],
        };
    }
}
