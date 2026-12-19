<?php

namespace App\Support;

use App\Models\Institution;

final readonly class IdentiteEcole
{
    public string $couleur;

    public string $encre;

    public bool $pirogue;

    public function __construct(?Institution $ecole)
    {
        $fond = $ecole->brand_colour ?? '';
        $this->couleur = preg_match('/^#[a-fA-F0-9]{6}$/D', $fond) === 1 ? $fond : '#475569';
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
