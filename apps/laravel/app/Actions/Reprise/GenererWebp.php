<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use GdImage;

/** Réencodage à partir des pixels. Aucune métadonnée de l'appareil ni miniature source n'est recopiée. */
final class GenererWebp
{
    private const OCTETS = 12 * 1024 * 1024;

    private const PIXELS = 24_000_000;

    /** @return array{image:string,apercu:string,width:int,height:int} */
    public function handle(string $fichier): array
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            throw new RepriseImpossible('Activer GD avec prise en charge WebP pour reprendre les images.');
        }

        $contenu = @file_get_contents($fichier, length: self::OCTETS + 1);
        $dimensions = $contenu !== false && strlen($contenu) <= self::OCTETS ? @getimagesizefromstring($contenu) : false;
        if ($dimensions === false || ! in_array($dimensions[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] * $dimensions[1] > self::PIXELS) {
            throw new RepriseImpossible('Image trop lourde ou format inattendu. Vérifier la copie des médias.');
        }
        $original = @imagecreatefromstring($contenu);
        if (! $original) {
            throw new RepriseImpossible('Image illisible dans la copie des médias.');
        }

        if ($dimensions[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($fichier, 'IFD0')['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($original, IMG_FLIP_HORIZONTAL);
            }
            $angle = match ($orientation) {
                3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
            };
            if ($angle !== 0) {
                $original = imagerotate($original, $angle, 0) ?: throw new RepriseImpossible('Orientation de l’image à vérifier.');
            }
        }

        $image = $this->reduire($original, 1280);
        $apercu = $this->reduire($original, 440);

        return [
            'image' => $this->webp($image, 80), 'apercu' => $this->webp($apercu, 74),
            'width' => imagesx($image), 'height' => imagesy($image),
        ];
    }

    private function reduire(GdImage $original, int $limite): GdImage
    {
        $x = imagesx($original);
        $y = imagesy($original);
        $rapport = min(1, $limite / max($x, $y));
        $largeur = max(1, (int) round($x * $rapport));
        $hauteur = max(1, (int) round($y * $rapport));
        $image = imagecreatetruecolor($largeur, $hauteur);
        if (! $image) {
            throw new RepriseImpossible('Impossible de préparer les deux tailles d’image.');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $original, 0, 0, 0, 0, $largeur, $hauteur, $x, $y);

        return $image;
    }

    private function webp(GdImage $image, int $qualite): string
    {
        ob_start();
        try {
            $ok = @imagewebp($image, null, $qualite);
            $octets = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $dimensions = $octets ? @getimagesizefromstring($octets) : false;
        if (! $ok || ! $dimensions || $dimensions[2] !== IMAGETYPE_WEBP) {
            throw new RepriseImpossible('Impossible de générer un WebP valide.');
        }

        return $octets;
    }
}
