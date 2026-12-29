<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Illuminate\Database\Connection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

/** Inventaire de la copie privée. Seule l'empreinte entre dans le plan, seuls des nombres sortent. */
final class InventorierLesMedias
{
    public function handle(Connection $source, RapportDeReprise $rapport, ?string $dossier): string
    {
        $stock = ! $rapport->nombre('indisponible.fichiers_source');
        $objets = $stock ? "union all select name, 'objet', null from storage.objects where bucket_id = 'releves'" : '';
        $references = [];
        foreach ($source->cursor(<<<SQL
            select storage_path, usage, id from (
                select storage_path, 'catalogue' as usage, id from public.campus_media
                union all select thumb_path, 'miniature', id from public.campus_media where thumb_path is not null
                union all select storage_path, 'visible', id from public.public_campus_media
                union all select storage_path, 'visible', id from public.public_campus_photos
                union all select p.storage_path, case when f.status = 'a_valider' then 'attente'
                    when f.id is null then 'sans_releve' else 'historique' end, p.id
                    from public.field_submission_photos p left join public.field_submissions f on f.id = p.submission_id
                union all select storage_path, 'suppression', null from prive.media_cleanup_queue
                $objets
            ) r order by storage_path collate "C", usage, id
            SQL) as $ligne) {
            $chemin = $ligne->storage_path;
            if (! is_string($chemin) || $chemin === '' || str_starts_with($chemin, '/')
                || preg_match('~(?:^|/)(?:\.{0,2})(?:/|$)|[[:cntrl:]]~', $chemin) || str_contains($chemin, '\\')) {
                throw new RepriseImpossible('Chemin de média source incohérent. Vérifier la copie locale.');
            }
            $references[$chemin][$ligne->usage][] = $ligne->id;
        }

        $fichiers = $dossier === null ? null : $this->fichiers($dossier);
        if ($fichiers === null) {
            $rapport->compter('stock.non_mesure');
        } else {
            $rapport->compter('stock.fichiers', count($fichiers));
            $rapport->compter('stock.sans_reference', count(array_diff_key($fichiers, $references)));
        }
        foreach ($references as $chemin => $usages) {
            $visible = isset($usages['visible']);
            $attente = isset($usages['attente']);
            $supprime = isset($usages['suppression']);
            $prive = array_diff($usages['catalogue'] ?? [], $usages['visible'] ?? []) !== [];
            if (($visible || $attente) && ($prive || $supprime || isset($usages['miniature']) || ($visible && $attente))) {
                throw new RepriseImpossible('Un même chemin désigne une pièce à reprendre et une autre référence protégée.');
            }
            foreach (['catalogue_prive' => $prive, 'originaux_hors_attentes' => isset($usages['historique']),
                'sans_releve' => isset($usages['sans_releve']), 'miniatures' => isset($usages['miniature']),
                'suppressions' => $supprime, 'absents' => $fichiers !== null && ! isset($fichiers[$chemin]) && ! $supprime,
                'retraits_presents' => $supprime && isset($fichiers[$chemin]),
                'hors_registre' => $stock && ! isset($usages['objet']) && ! $supprime,
                'objets_seuls' => isset($usages['objet']) && count($usages) === 1] as $cle => $oui) {
                if ($oui) {
                    $rapport->compter('stock.'.$cle);
                }
            }
        }

        // Même chemin et même contenu ne suffisent pas si une photo change de propriétaire ou de statut.
        $empreinte = hash_init('sha256');
        hash_update($empreinte, serialize([$stock, $references, $fichiers]));
        foreach (['public.campus_media', 'public.field_submission_photos', 'prive.media_cleanup_queue'] as $table) {
            hash_update($empreinte, $table);
            foreach ($source->cursor("select to_jsonb(m)::text as ligne from $table m order by to_jsonb(m)::text collate \"C\"") as $objet) {
                hash_update($empreinte, $objet->ligne."\n");
            }
        }

        return hash_final($empreinte);
    }

    /** @return array<string,string> */
    private function fichiers(string $dossier): array
    {
        $racine = realpath($dossier);
        if (! str_starts_with($dossier, '/') || ! $racine || $racine === '/' || ! is_dir($racine) || is_link(rtrim($dossier, '/'))) {
            throw new RepriseImpossible('Copie du bucket attendue dans un répertoire local dédié.');
        }
        $fichiers = [];
        try {
            $dossiers = new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($dossiers, RecursiveIteratorIterator::SELF_FIRST) as $entree) {
                if ($entree->isLink() || $entree->getRealPath() !== $entree->getPathname()) {
                    throw new RepriseImpossible('Lien ou chemin détourné dans la copie des médias.');
                }
                if ($entree->isDir()) {
                    continue;
                }
                clearstatcache(true, $entree->getPathname());
                $stat = @lstat($entree->getPathname());
                $empreinte = $entree->isFile() && $stat && $stat['nlink'] === 1 ? @hash_file('sha256', $entree->getPathname()) : false;
                if ($empreinte === false) {
                    throw new RepriseImpossible('Objet illisible ou non ordinaire dans la copie des médias.');
                }
                $fichiers[substr($entree->getPathname(), strlen($racine) + 1)] = $empreinte;
            }
        } catch (UnexpectedValueException) {
            throw new RepriseImpossible('Inventaire de la copie locale impossible.');
        }
        ksort($fichiers, SORT_STRING);

        return $fichiers;
    }
}
