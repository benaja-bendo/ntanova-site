<?php

namespace App\Enums;

enum PermissionInterne: string
{
    case Entrer = 'entrer';
    case Relire = 'relire';
    case Decider = 'decider';
    case Publier = 'publier';
    case Acces = 'acces';
    case Assister = 'assister';
    case PublierSansCompte = 'publier_sans_compte';
}
