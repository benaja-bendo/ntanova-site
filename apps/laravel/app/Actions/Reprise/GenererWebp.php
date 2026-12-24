<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use GdImage;

/** Réencodage à partir des pixels. Aucune métadonnée de l'appareil ni miniature source n'est recopiée. */
final class GenererWebp
{
    private const OCTETS = 12 * 1024 * 1024;

    private const PIXELS = 24_000_000;

    /** Le grand côté de l'aperçu servi dans une page. Une couverture s'y montre en large : elle en demande davantage. */
    public const APERCU = 440;

    public const APERCU_LARGE = 800;

    /** Une page publique reste sous 200 Ko : son image la plus grande n'en prend jamais la moitié. */
    private const OCTETS_APERCU = 70_000;

    /** Le vert du site, celui des zones cachées. */
    private const MASQUE = 0x104D3B;

    /**
     * @param  list<array{float,float,float,float}>  $masques  zones pleines, en parts de l'image une fois redressée
     * @return array{image:string,apercu:string,width:int,height:int}
     */
    public function handle(string $fichier, int $grandCote = self::APERCU, array $masques = []): array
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

        // Avant toute réduction : aucune taille ne garde un point de ce qui est caché.
        if ($masques !== []) {
            $this->cacher($original, $masques);
        }

        $image = $this->reduire($original, 1280);

        return [
            'image' => $this->webp($image, 80), 'apercu' => $this->leger($this->reduire($original, $grandCote)),
            'width' => imagesx($image), 'height' => imagesy($image),
        ];
    }

    /** Le petit carré des listes, taillé dans un aperçu déjà contrôlé. En hauteur, l'enseigne est plutôt en haut. */
    public function vignette(string $fichier, int $cote = 144): string
    {
        $apercu = @imagecreatefromstring((string) @file_get_contents($fichier));
        $image = imagecreatetruecolor($cote, $cote);
        if (! $apercu || ! $image) {
            throw new RepriseImpossible('Aperçu illisible.');
        }
        [$x, $y] = [imagesx($apercu), imagesy($apercu)];
        $carre = min($x, $y);
        imagecopyresampled($image, $apercu, 0, 0, intdiv($x - $carre, 2), intdiv($y - $carre, 4), $cote, $cote, $carre, $carre);

        return $this->webp($image, 70);
    }

    /** Une couleur unie du site, sans flou ni transparence, débordant de deux points sur chaque bord.
     * @param  list<array{float,float,float,float}>  $zones
     */
    private function cacher(GdImage $image, array $zones): void
    {
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        [$x, $y] = [imagesx($image), imagesy($image)];
        foreach ($zones as [$gauche, $haut, $largeur, $hauteur]) {
            imagefilledrectangle($image, max(0, (int) floor($gauche * $x) - 2), max(0, (int) floor($haut * $y) - 2),
                min($x - 1, (int) ceil(($gauche + $largeur) * $x) + 1), min($y - 1, (int) ceil(($haut + $hauteur) * $y) + 1), self::MASQUE);
        }
    }

    private function leger(GdImage $apercu): string
    {
        foreach ([74, 60, 46, 32] as $qualite) {
            $octets = $this->webp($apercu, $qualite);
            if (strlen($octets) <= self::OCTETS_APERCU) {
                break;
            }
        }

        return $octets;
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
