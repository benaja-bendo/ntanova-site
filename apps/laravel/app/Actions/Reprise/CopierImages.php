<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Illuminate\Support\Facades\Storage;

/**
 * Un seul flux temporaire pour les originaux privés et les WebP de l'instantané. Les fichiers définitifs sont créés
 * exclusivement après rapprochement des lignes. Un rejeu ne crée ni ne remplace aucun fichier.
 */
final class CopierImages
{
    /** @var resource|null */
    private $reserve = null;

    /** @var array<string,array{empreinte:string,taille:int}> */
    private array $fichiers = [];

    /** @var list<string> */
    private array $crees = [];

    private ?string $marqueur = null;

    public function __construct(public readonly ?string $dossier, private bool $ecrire) {}

    /** @return array{storage_path:string,thumb_path:string,sha256:string,thumb_sha256:string,width:int,height:int} */
    public function preparer(string $chemin, string $code, int $apercu = GenererWebp::APERCU): array
    {
        if (! $this->dossier || ! str_starts_with($this->dossier, '/') || ! ($racine = realpath($this->dossier))
            || $racine === '/' || ! is_dir($racine)) {
            throw new RepriseImpossible('Une image publique est référencée. Indiquer --medias avec le chemin absolu de la copie locale du bucket releves.');
        }
        $fichier = $racine.'/'.$chemin;
        if (! preg_match('~^[a-z0-9][a-z0-9_./-]{0,200}$~D', $chemin) || str_contains($chemin, '..')
            || realpath($fichier) !== $fichier || ! is_file($fichier)) {
            throw new RepriseImpossible('Un fichier public est absent ou son chemin ne désigne pas un fichier de la copie des médias.');
        }

        $rendus = (new GenererWebp)->handle($fichier, $apercu);

        [$image, $empreinte] = $this->retenir($code, $rendus['image']);
        [$apercu, $empreinteApercu] = $this->retenir($code.'-apercu', $rendus['apercu']);

        return [
            'storage_path' => $image, 'thumb_path' => $apercu, 'sha256' => $empreinte,
            'thumb_sha256' => $empreinteApercu, 'width' => $rendus['width'], 'height' => $rendus['height'],
        ];
    }

    /** @return array{path:string,sha256:string} */
    public function original(object $photo): array
    {
        $suffixe = match ($photo->mime) {
            'image/webp' => 'webp',
            'image/jpeg' => 'jpg',
            default => throw new RepriseImpossible('Format de preuve privée inconnu.'),
        };
        $chemin = "$photo->submission_id/$photo->id";
        if (! $this->dossier || ! str_starts_with($this->dossier, '/') || ! ($racine = realpath($this->dossier))
            || $racine === '/' || $photo->storage_path !== "$chemin.$suffixe"
            || $photo->bytes < 1 || $photo->bytes >= 200000
            || $photo->width < 1 || $photo->height < 1 || max($photo->width, $photo->height) > 1280
            || config('espaces.disque') !== 'local') {
            throw new RepriseImpossible('Preuve privée non conforme. Vérifier la copie locale, le disque, les dimensions et le format.');
        }
        $fichier = $racine.'/'.$photo->storage_path;
        $octets = realpath($fichier) === $fichier && is_file($fichier) ? @file_get_contents($fichier, length: 200000) : false;
        $taille = $octets !== false && strlen($octets) === $photo->bytes ? @getimagesizefromstring($octets) : false;
        if (! $taille || $taille['mime'] !== $photo->mime || $taille[0] !== $photo->width || $taille[1] !== $photo->height
            || ! function_exists('imagecreatefromstring') || ! @imagecreatefromstring($octets)) {
            throw new RepriseImpossible('Original privé absent ou illisible. Vérifier la copie et GD.');
        }
        $destination = 'releves/'.$chemin;
        $empreinte = hash('sha256', $octets);
        $this->reserver($destination, $octets, $empreinte);

        return ['path' => $destination, 'sha256' => $empreinte];
    }

    /** @return array{string,string} */
    private function retenir(string $code, string $octets): array
    {
        $empreinte = hash('sha256', $octets);
        $chemin = 'annuaire/'.$code.'-'.$empreinte.'.webp';
        $this->reserver($chemin, $octets, $empreinte);

        return [$chemin, $empreinte];
    }

    private function reserver(string $chemin, string $octets, string $empreinte): void
    {
        $taille = strlen($octets);
        if (isset($this->fichiers[$chemin])) {
            throw new RepriseImpossible('Deux images ont la même destination.');
        }
        if ($this->ecrire) {
            $this->reserve ??= @tmpfile() ?: throw new RepriseImpossible('Stockage temporaire indisponible.');
            if (@fwrite($this->reserve, $octets) !== $taille) {
                throw new RepriseImpossible('Stockage temporaire des images incomplet.');
            }
        }
        $this->fichiers[$chemin] = compact('empreinte', 'taille');
    }

    /** Nombre de fichiers vérifiés, originaux, images et aperçus. */
    public function installer(bool $dejaImporte): int
    {
        $racine = realpath(Storage::disk('local')->path(''));
        $public = realpath(public_path());
        if (! $racine || ($public && str_starts_with($racine.'/', $public.'/'))) {
            throw new RepriseImpossible('Le disque local des images doit être privé.');
        }
        $marqueur = $racine.'/.reprise-en-cours';
        clearstatcache(true, $marqueur);
        if (is_link($marqueur) || file_exists($marqueur)) {
            throw new RepriseImpossible('Reprise interrompue. Isoler la cible et rapprocher la base et le disque privé avant de continuer.');
        }
        if ($this->fichiers === []) {
            return 0;
        }
        if ($this->ecrire && ! $dejaImporte) {
            if (! $this->reserve || ! rewind($this->reserve)) {
                throw new RepriseImpossible('Stockage temporaire des images inaccessible.');
            }
            // Un arrêt brutal peut précéder ou suivre la validation SQL. Ne jamais deviner lequel.
            $flux = @fopen($marqueur, 'xb');
            if (! $flux) {
                throw new RepriseImpossible('Impossible de réserver le disque privé pour la reprise.');
            }
            $this->marqueur = $marqueur;
            fclose($flux);
        }

        foreach ($this->fichiers as $chemin => $attendu) {
            $dossier = $racine;
            foreach (explode('/', dirname($chemin)) as $segment) {
                $dossier .= '/'.$segment;
                if (is_link($dossier) || (file_exists($dossier) && ! is_dir($dossier))) {
                    throw new RepriseImpossible('Répertoire des images non conforme.');
                }
                if ($this->ecrire && ! $dejaImporte && ! is_dir($dossier) && ! @mkdir($dossier, 0700)) {
                    throw new RepriseImpossible('Répertoire des images indisponible.');
                }
            }
            $destination = $racine.'/'.$chemin;
            if (is_link($destination) || (! $dejaImporte && file_exists($destination))) {
                throw new RepriseImpossible('Une destination d’image est déjà occupée. Aucun écrasement.');
            }
            if (! $dejaImporte && $this->ecrire) {
                $this->creer($destination, $attendu['taille']);
            }
            if (($dejaImporte || $this->ecrire) && (! is_file($destination) || @hash_file('sha256', $destination) !== $attendu['empreinte'])) {
                throw new RepriseImpossible('Un fichier cible est absent ou modifié. Vérifier les retraits avant toute reprise.');
            }
        }

        return count($this->fichiers);
    }

    private function creer(string $destination, int $taille): void
    {
        $flux = @fopen($destination, 'xb');
        if (! $flux) {
            throw new RepriseImpossible('Impossible de créer une image sans écraser un fichier.');
        }
        $this->crees[] = $destination;
        try {
            if (! $this->reserve || ! @chmod($destination, 0600)
                || @stream_copy_to_stream($this->reserve, $flux, $taille) !== $taille) {
                throw new RepriseImpossible('Écriture incomplète sur le disque privé.');
            }
        } finally {
            fclose($flux);
        }
    }

    public function annuler(): void
    {
        $echec = false;
        foreach ($this->crees as $fichier) {
            if (! @unlink($fichier) && file_exists($fichier)) {
                $echec = true;
            }
        }
        if ($echec) {
            throw new RepriseImpossible('Nettoyage incomplet. Isoler le stockage et rapprocher les fichiers avant toute reprise.');
        }
        $this->terminer();
    }

    public function terminer(): void
    {
        if ($this->marqueur !== null && ! @unlink($this->marqueur)) {
            throw new RepriseImpossible('Marqueur de reprise conservé. Rapprocher la base et le disque avant de continuer.');
        }
        $this->marqueur = null;
    }
}
