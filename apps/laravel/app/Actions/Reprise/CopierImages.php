<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Illuminate\Support\Facades\Storage;

/**
 * Un seul flux temporaire pour les WebP de l'instantané. Les fichiers définitifs sont créés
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

    public function __construct(private ?string $dossier, private bool $ecrire) {}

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

    /** @return array{string,string} */
    private function retenir(string $code, string $octets): array
    {
        $empreinte = hash('sha256', $octets);
        $chemin = 'annuaire/'.$code.'-'.$empreinte.'.webp';
        $taille = strlen($octets);
        if (isset($this->fichiers[$chemin])) {
            throw new RepriseImpossible('Deux images publiques ont la même destination.');
        }
        if ($this->ecrire) {
            $this->reserve ??= @tmpfile() ?: throw new RepriseImpossible('Stockage temporaire indisponible.');
            if (@fwrite($this->reserve, $octets) !== $taille) {
                throw new RepriseImpossible('Stockage temporaire des images incomplet.');
            }
        }
        $this->fichiers[$chemin] = compact('empreinte', 'taille');

        return [$chemin, $empreinte];
    }

    /** Nombre de rendus vérifiés, y compris les aperçus. */
    public function installer(bool $dejaImporte): int
    {
        if ($this->fichiers === []) {
            return 0;
        }

        $racine = realpath(Storage::disk('local')->path(''));
        $public = realpath(public_path());
        if (! $racine || ($public && str_starts_with($racine.'/', $public.'/'))) {
            throw new RepriseImpossible('Le disque local des images doit être privé.');
        }
        $dossier = $racine.'/annuaire';
        if (is_link($dossier) || (file_exists($dossier) && ! is_dir($dossier))) {
            throw new RepriseImpossible('Répertoire des images non conforme.');
        }
        if ($this->ecrire && ! $dejaImporte) {
            if (! is_dir($dossier) && ! @mkdir($dossier, 0700)) {
                throw new RepriseImpossible('Répertoire des images indisponible.');
            }
            if (! $this->reserve || ! rewind($this->reserve)) {
                throw new RepriseImpossible('Stockage temporaire des images inaccessible.');
            }
        }

        foreach ($this->fichiers as $chemin => $attendu) {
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
        foreach ($this->crees as $fichier) {
            @unlink($fichier);
        }
    }
}
