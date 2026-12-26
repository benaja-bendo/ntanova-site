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

    /** Le geste seul, pour « ne pourra plus… ». Entrer n'en est pas un : l'écran le dit à part. */
    public function geste(): ?string
    {
        return match ($this) {
            self::Entrer => null,
            self::Relire => 'relire ce que les écoles envoient',
            self::Decider => 'décider de ce qui est accepté',
            self::Publier => 'mettre en ligne ce qui a été accepté',
            self::Acces => 'donner ou retirer des accès',
            self::Assister => 'aider les personnes qui n’arrivent pas à entrer',
            self::PublierSansCompte => 'publier pour une école sans compte',
        };
    }
}
