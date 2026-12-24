<?php

namespace App\Support;

use App\Models\Institution;

final readonly class IdentiteEcole
{
    public string $couleur;

    public string $encre;

    public bool $pirogue;

    /** Deux lettres au plus, pour une école sans photo : les premiers mots qui portent son nom. */
    public string $initiales;

    public function __construct(?Institution $ecole)
    {
        $fond = $ecole->brand_colour ?? '';
        $this->couleur = preg_match('/^#[a-fA-F0-9]{6}$/D', $fond) === 1 ? $fond : '#475569';
        $mots = preg_split('/[^\p{L}\p{N}]+/u', (string) $ecole?->name, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $forts = array_filter($mots, fn (string $mot): bool => mb_strlen($mot) > 1 && ! in_array(mb_strtolower($mot), ['de', 'du', 'des', 'la', 'le', 'les', 'et', 'aux'], true));
        $this->initiales = mb_strtoupper(implode('', array_map(fn (string $mot): string => mb_substr($mot, 0, 1), array_slice($forts ?: $mots, 0, 2))));
        $this->pirogue = $ecole?->emblem === 'pirogue';

        // Luminance relative sRGB et meilleur contraste noir ou blanc (WCAG 2.2).
        $luminance = 0;
        foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $debut => $poids) {
            $canal = hexdec(substr($this->couleur, $debut, 2)) / 255;
            $luminance += $poids * ($canal <= 0.04045 ? $canal / 12.92 : (($canal + 0.055) / 1.055) ** 2.4);
        }
        $this->encre = ($luminance + 0.05) / 0.05 >= 1.05 / ($luminance + 0.05) ? '#000000' : '#ffffff';
    }
}
