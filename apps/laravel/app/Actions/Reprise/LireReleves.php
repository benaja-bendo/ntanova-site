<?php

namespace App\Actions\Reprise;

use Illuminate\Database\Connection;

final class LireReleves
{
    /**
     * Conserver l'observation d'origine indépendamment des corrections apportées au catalogue.
     *
     * @param  array<string,true>  $comptes
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    public function handle(Connection $source, RapportDeReprise $rapport, CatalogueLu $catalogue, array $comptes): array
    {
        $releves = $ecarts = [];
        $lignes = $source->table('public.field_submissions as f')
            ->select('id', 'relay_id', 'campus_id', 'sign_name', 'status', 'taken_at', 'received_at', 'accuracy_m')
            ->selectRaw(LireCatalogue::coordonnees($source, 'field_submissions'))
            ->selectRaw("(to_jsonb(f) - 'position')::text as payload");

        foreach ($lignes->lazyById(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('releves.lus');
            if (! isset($comptes[$ligne->relay_id]) || ($ligne->campus_id !== null && ! isset($catalogue->sites[$ligne->campus_id]))) {
                $rapport->compter('releves.a_part');
                $ecarts[] = [
                    'id' => hash('sha256', 'releve:'.$ligne->id), 'family' => 'releves',
                    'reason' => ! isset($comptes[$ligne->relay_id]) ? 'auteur_absent' : 'site_absent',
                    'source_table' => 'public.field_submissions', 'source_record' => json_encode($ligne, JSON_THROW_ON_ERROR),
                ];

                continue;
            }
            $releves[] = ['origin' => 'import', ...(array) $ligne];
        }

        return [$releves, $ecarts];
    }
}
