<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use GdImage;
use Illuminate\Support\Str;

final class ApercuSocial
{
    private const VERT = 0x104D3B;

    private const FOND = 0xFBF8EE;

    private const OR = 0xFFCA49;

    public function png(?Campus $site): string
    {
        $image = $this->fond();
        for ($i = 0; $i < 9; $i++) {
            for ($j = 0; $j <= 8; $j++) {
                imagefilledellipse($image, 910 + 37 * $i, 85 + 37 * $j, 13, 13, 0x33715B);
            }
        }
        imagefilledellipse($image, 1030, 215, 100, 100, self::OR);
        imagefilledellipse($image, 1030, 215, 36, 36, self::VERT);
        $this->textes($image, $site?->institution->name ?? 'Trouver une école ou une formation au Congo', $this->lieu($site), 1200);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Le nom et le lieu à gauche, la photo de la page à droite. Prise en hauteur, elle demande moins de largeur. */
    public function jpeg(Campus $site, string $photo): string
    {
        $image = $this->fond();
        $source = imagecreatefromwebp($photo);
        if ($source !== false) {
            [$x, $y] = [imagesx($source), imagesy($source)];
            $largeur = $y > $x ? 480 : 660;
            $rapport = min($x / $largeur, $y / 630);
            [$prisX, $prisY] = [(int) round($largeur * $rapport), (int) round(630 * $rapport)];
            imagecopyresampled($image, $source, 1200 - $largeur, 0, intdiv($x - $prisX, 2), intdiv($y - $prisY, 4), $largeur, 630, $prisX, $prisY);
            $this->textes($image, $site->institution->name, $this->lieu($site), 1200 - $largeur);
        }
        ob_start();
        imagejpeg($image, null, 78);

        return (string) ob_get_clean();
    }

    private function fond(): GdImage
    {
        $image = imagecreatetruecolor(1200, 630);
        imagefill($image, 0, 0, self::VERT);

        return $image;
    }

    private function lieu(?Campus $site): string
    {
        return implode(' · ', array_unique(array_filter([$site?->label, $site?->district, $site?->city]))) ?: 'République du Congo';
    }

    private function textes(GdImage $image, string $titre, string $lieu, int $largeur): void
    {
        $gras = resource_path('polices/poppins-700.ttf');
        $texte = resource_path('polices/nunito-sans-400.ttf');
        // À côté d'une photo, il reste moins de la moitié de l'image : le nom se resserre et peut prendre une ligne de plus.
        $etroit = $largeur < 1200;
        [$corps, $pas, $lignesMax, $place] = $etroit ? [36, 60, 5, $largeur - 122] : [45, 78, 4, 800];
        imagettftext($image, 32, 0, 72, 93, self::OR, $gras, 'NTanova');
        $lignes = [''];
        foreach (explode(' ', Str::squish($titre)) as $mot) {
            $i = count($lignes) - 1;
            $suite = trim($lignes[$i].' '.$mot);
            if ($lignes[$i] !== '' && imagettfbbox($corps, 0, $gras, $suite)[2] > $place) {
                $lignes[] = $mot;
            } else {
                $lignes[$i] = $suite;
            }
        }
        foreach (array_slice($lignes, 0, $lignesMax) as $i => $ligne) {
            $coupee = $i === $lignesMax - 1 && count($lignes) > $lignesMax ? '…' : '';
            imagettftext($image, $corps, 0, 72, ($etroit ? 185 : 201) + $pas * $i, self::FOND, $gras, $this->limiter($ligne.$coupee, $gras, $corps, $etroit ? $place : 810));
        }
        imagefilledrectangle($image, 0, 500, $etroit ? $largeur - 1 : 1200, 630, self::FOND);
        imagettftext($image, 28, 0, 72, 580, self::VERT, $texte, $this->limiter($lieu, $texte, 28, $etroit ? $place : 1050));
    }

    private function limiter(string $ligne, string $police, int $taille, int $largeur): string
    {
        while (imagettfbbox($taille, 0, $police, $ligne)[2] > $largeur) {
            $ligne = mb_substr($ligne, 0, -2).'…';
        }

        return $ligne;
    }
}
