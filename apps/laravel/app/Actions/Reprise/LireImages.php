<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use App\Models\CampusMedia;
use Illuminate\Database\Connection;

/**
 * Une photo de terrain n'est éligible qu'à travers les deux projections publiques.
 * La même enseigne peut avoir été explicitement choisie comme couverture.
 */
final class LireImages
{
    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @return array{list<array<string,mixed>>,array<string,array<string,string>>}
     */
    public function handle(Connection $source, RapportDeReprise $rapport, array $sites, CopierImages $copies): array
    {
        if ($source->scalar(<<<'SQL'
            select exists(
                select from prive.media_cleanup_queue q
                join (select storage_path from public.public_campus_media
                    union all select storage_path from public.public_campus_photos) p using (storage_path)
            )
            SQL)) {
            throw new RepriseImpossible('Une image annoncée publique figure parmi les suppressions. Vérifier le retrait avant reprise.');
        }
        $medias = $codes = $proprietaires = [];
        $ecoles = array_fill_keys(array_column(array_filter($sites, CatalogueLu::publie(...)), 'institution_id'), true);
        $galerie = $source->table('public.public_campus_media')->select('id', 'campus_id', 'institution_id',
            'kind', 'subject', 'storage_path', 'caption', 'sort_order', 'taken_at', 'alt_text', 'source')
            ->lazyById(AnalyserLaSource::LOT);
        $enseignes = $source->table('public.public_campus_photos')->select('id', 'campus_id', 'storage_path', 'taken_at')
            ->selectRaw("null as institution_id, 'signboard' as kind, null as subject, null as caption,
                0 as sort_order, null as alt_text, 'terrain' as source")
            ->lazyById(AnalyserLaSource::LOT);

        foreach ($galerie->concat($enseignes) as $ligne) {
            $rapport->compter('medias.lus');
            $site = $ligne->campus_id;
            $ecole = $ligne->institution_id;
            $chemin = $ligne->storage_path;
            $logo = $ligne->kind === 'logo';
            if (! in_array($ligne->kind, ['logo', 'cover', 'gallery', 'signboard'], true)
                || ($logo && ($site !== null || ! isset($ecoles[$ecole])))
                || (! $logo && ($ecole !== null || ! CatalogueLu::publie($sites[$site] ?? null)))) {
                throw new RepriseImpossible('Une image publique est sans propriétaire publié ou sa rubrique est inconnue.');
            }

            // Une deuxième URL pour la même image permettrait de la voir après retrait.
            if (isset($proprietaires[$chemin])) {
                if ($ligne->kind !== 'signboard' || ! isset($codes[$site][$chemin])) {
                    throw new RepriseImpossible('Une image publique a plusieurs propriétaires ou plusieurs usages. Vérifier la copie.');
                }
                $rapport->compter('medias.a_part');
                $rapport->compter('medias.enseignes_deja_reprises');

                continue;
            }

            $code = 'm-'.substr(hash('sha256', 'image:'.$ligne->id), 0, 20);
            $proprietaires[$chemin] = true;
            if ($site !== null) {
                $codes[$site][$chemin] = $code;
            }
            unset($ligne->storage_path);
            $medias[] = [
                ...(array) $ligne,
                'taken_at' => CompteSupabase::horodatage($ligne->taken_at), 'retired_at' => null, 'public_code' => $code,
                ...$copies->preparer($chemin, $code, CampusMedia::grandCote($ligne->kind)),
            ];
        }

        return [$medias, $codes];
    }
}
