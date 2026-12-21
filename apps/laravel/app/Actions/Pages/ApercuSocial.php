<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use Illuminate\Support\Str;

final class ApercuSocial
{
    public function png(?Campus $site): string
    {
        $gras = resource_path('polices/poppins-700.ttf');
        $texte = resource_path('polices/nunito-sans-400.ttf');
        $image = imagecreatetruecolor(1200, 630);
        $vert = 0x104D3B;
        $fond = 0xFBF8EE;
        $or = 0xFFCA49;
        imagefill($image, 0, 0, $vert);
        for ($i = 0; $i < 9; $i++) {
            for ($j = 0; $j <= 8; $j++) {
                imagefilledellipse($image, 910 + 37 * $i, 85 + 37 * $j, 13, 13, 0x33715B);
            }
        }
        imagefilledellipse($image, 1030, 215, 100, 100, $or);
        imagefilledellipse($image, 1030, 215, 36, 36, $vert);
        imagettftext($image, 32, 0, 72, 93, $or, $gras, 'NTanova');
        $titre = $site?->institution->name ?? 'Trouver une école ou une formation au Congo';
        $lignes = [''];
        foreach (explode(' ', Str::squish($titre)) as $mot) {
            $i = count($lignes) - 1;
            $suite = trim($lignes[$i].' '.$mot);
            if ($lignes[$i] !== '' && imagettfbbox(45, 0, $gras, $suite)[2] > 800) {
                $lignes[] = $mot;
            } else {
                $lignes[$i] = $suite;
            }
        }
        foreach (array_slice($lignes, 0, 4) as $i => $ligne) {
            imagettftext($image, 45, 0, 72, 201 + 78 * $i, $fond, $gras, $this->limiter($ligne.($i === 3 && count($lignes) > 4 ? '…' : ''), $gras, 45, 810));
        }
        imagefilledrectangle($image, 0, 500, 1200, 630, $fond);
        $lieu = implode(' · ', array_unique(array_filter([$site?->label, $site?->district, $site?->city]))) ?: 'République du Congo';
        imagettftext($image, 28, 0, 72, 580, $vert, $texte, $this->limiter($lieu, $texte, 28, 1050));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function limiter(string $ligne, string $police, int $taille, int $largeur): string
    {
        while (imagettfbbox($taille, 0, $police, $ligne)[2] > $largeur) {
            $ligne = mb_substr($ligne, 0, -2).'…';
        }

        return $ligne;
    }
}
