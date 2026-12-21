<?php

namespace App\Actions\Reprise;

use App\Actions\Pages\FraisPublics;
use App\Exceptions\RepriseImpossible;
use Illuminate\Database\Connection;

/**
 * Une copie restaurée peut lire au-delà des droits d'un visiteur. Rejouer les conditions de publication
 * avant de rattacher un tarif ou une formation. Ne jamais copier le prospectus de travail.
 */
final class LireEnseignement
{
    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @param  list<array<string,mixed>>  $ecarts
     * @return array<string,list<array<string,mixed>>>
     */
    public function handle(Connection $source, RapportDeReprise $rapport, array $sites, array &$ecarts): array
    {
        $domaines = $this->domaines($source, $rapport);
        $cycles = $this->cycles($source, $rapport, $sites, $ecarts);
        $formations = $this->formations($source, $rapport, $cycles, $ecarts);

        return [
            'education_domains' => $domaines,
            'campus_cycles' => array_values($cycles),
            'campus_programs' => array_values($formations),
            'campus_fees' => $this->frais($source, $rapport, $cycles, $formations, $ecarts),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function domaines(Connection $source, RapportDeReprise $rapport): array
    {
        $attente = $source->table('public.education_domains')->select('id', 'slug', 'name', 'parent_id', 'sort_order')
            ->orderBy('id')->get()->keyBy('id')->all();
        $rapport->compter('domaines.lus', count($attente));
        $domaines = [];
        while ($attente !== []) {
            $avant = count($attente);
            foreach ($attente as $id => $domaine) {
                if ($domaine->parent_id === null || isset($domaines[$domaine->parent_id])) {
                    $domaines[$id] = (array) $domaine;
                    unset($attente[$id]);
                }
            }
            if (count($attente) === $avant) {
                throw new RepriseImpossible('Domaine de formation sans parent ou lien circulaire.');
            }
        }

        return array_values($domaines);
    }

    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @param  list<array<string,mixed>>  $ecarts
     * @return array<string,array<string,mixed>>
     */
    private function cycles(Connection $source, RapportDeReprise $rapport, array $sites, array &$ecarts): array
    {
        $cycles = [];
        $lignes = $source->table('public.campus_cycles as c')->select('id', 'campus_id', 'cycle', 'created_at')
            ->selectRaw('count(*) over (partition by campus_id, cycle) as total')
            ->selectRaw('exists (select 1 from public.public_campus_cycles v where v.campus_id = c.campus_id and v.cycle = c.cycle) as visible')
            ->orderBy('id');

        foreach ($lignes->lazy(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('cycles.lus');
            $motif = match (true) {
                $ligne->total !== 1 => 'cycle_ambigu',
                ! isset(FraisPublics::CYCLES[$ligne->cycle]) => 'cycle_inconnu',
                ! $ligne->visible || ! CatalogueLu::publie($sites[$ligne->campus_id] ?? null) => 'site_absent_ou_non_publie',
                default => null,
            };
            if ($motif !== null) {
                $this->isoler('campus_cycles', $ligne->id, $motif, $rapport, $ecarts);

                continue;
            }

            $cycles[$ligne->id] = [
                'id' => $ligne->id, 'campus_id' => $ligne->campus_id, 'cycle' => $ligne->cycle,
                ...$this->dates($ligne->created_at),
            ];
        }

        return $cycles;
    }

    /**
     * @param  array<string,array<string,mixed>>  $cycles
     * @param  list<array<string,mixed>>  $ecarts
     * @return array<string,array<string,mixed>>
     */
    private function formations(Connection $source, RapportDeReprise $rapport, array $cycles, array &$ecarts): array
    {
        $formations = [];
        $lignes = $source->table('public.campus_programs as p')
            ->leftJoin('public.public_campus_programs as v', 'v.program_id', '=', 'p.id')
            ->select('p.id', 'p.campus_cycle_id', 'p.domain_id', 'p.created_at', 'p.application_fee_confirmed_on', 'p.origin', 'v.campus_id',
                'v.cycle', 'v.title', 'v.diploma', 'v.domain_slug', 'v.domain_name', 'v.bac_track', 'v.duration_years',
                'v.admission_level', 'v.selection', 'v.application_fee_xaf', 'v.diploma_issuer', 'v.details_declared_on')
            ->selectRaw("coalesce(to_jsonb(v.rhythms), '[]'::jsonb)::text as schedules")
            ->selectRaw('count(*) over (partition by p.campus_cycle_id, lower(btrim(v.title))) as total')
            ->orderBy('p.id');

        foreach ($lignes->lazy(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('formations.lus');
            $cycle = $cycles[$ligne->campus_cycle_id] ?? null;
            $motif = match (true) {
                $cycle === null || $cycle['campus_id'] !== $ligne->campus_id || $cycle['cycle'] !== $ligne->cycle => 'cycle_non_publie',
                $ligne->total !== 1 => 'formation_ambigue',
                $ligne->domain_id !== null && $ligne->domain_slug === null => 'domaine_absent',
                blank($ligne->title) || mb_strlen($ligne->title) > 160 => 'intitule_invalide',
                default => null,
            };
            if ($motif !== null) {
                $this->isoler('campus_programs', $ligne->id, $motif, $rapport, $ecarts);

                continue;
            }

            $accord = $ligne->application_fee_confirmed_on !== null && $ligne->application_fee_xaf !== null && $ligne->details_declared_on !== null
                && $ligne->application_fee_confirmed_on >= $ligne->details_declared_on;
            $formations[$ligne->id] = [
                'id' => $ligne->id, 'campus_id' => $ligne->campus_id, 'cycle' => $ligne->cycle,
                'public_code' => 'f-'.substr(hash('sha256', 'formation:'.$ligne->id), 0, 20),
                'title' => $ligne->title, 'diploma' => $ligne->diploma, 'domain' => $ligne->domain_slug,
                'domain_name' => $ligne->domain_name, 'track' => $ligne->bac_track, 'schedules' => $ligne->schedules,
                'sessions' => '[]', 'duration' => $ligne->duration_years,
                'duration_unit' => $ligne->duration_years === null ? null : 'annee',
                'admission_level' => $ligne->admission_level, 'selection' => $ligne->selection,
                'application_fee_xaf' => $accord ? $ligne->application_fee_xaf : null,
                'application_fee_confirmed_on' => $accord ? $ligne->application_fee_confirmed_on : null,
                'diploma_issuer' => $ligne->diploma_issuer, 'details_declared_on' => $ligne->details_declared_on,
                'source' => 'astro', 'origin' => $ligne->origin, 'revision' => 1,
                ...$this->dates($ligne->created_at),
            ];
        }

        return $formations;
    }

    /**
     * @param  array<string,array<string,mixed>>  $cycles
     * @param  array<string,array<string,mixed>>  $formations
     * @param  list<array<string,mixed>>  $ecarts
     * @return list<array<string,mixed>>
     */
    private function frais(Connection $source, RapportDeReprise $rapport, array $cycles, array $formations, array &$ecarts): array
    {
        $ouverts = $frais = [];
        foreach ($cycles as $cycle) {
            $ouverts[$cycle['campus_id']][$cycle['cycle']] = true;
        }

        // Les montants dépourvus d'accord n'entrent jamais dans le processus PHP.
        foreach ($source->table('public.campus_fees')->whereNull('confirmed_on')->select('id')->lazyById(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('frais.lus');
            $this->isoler('campus_fees', $ligne->id, 'accord_absent', $rapport, $ecarts);
        }
        $lignes = $source->table('public.campus_fees')->whereNotNull('confirmed_on')->select('id', 'campus_id', 'cycle', 'program_id', 'level_label',
            'minimum', 'maximum', 'period', 'period_detail', 'registration', 're_registration', 'canteen', 'canteen_period',
            'school_year', 'declared_on', 'confirmed_on', 'note', 'billed_months', 'evidence', 'created_at');

        foreach ($lignes->lazyById(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('frais.lus');
            $formation = $formations[$ligne->program_id] ?? null;
            $motif = match (true) {
                ! isset($ouverts[$ligne->campus_id][$ligne->cycle]) => 'cycle_non_publie',
                $ligne->program_id !== null && ($formation === null || $formation['campus_id'] !== $ligne->campus_id
                    || $formation['cycle'] !== $ligne->cycle) => 'formation_hors_cycle',
                $ligne->declared_on === null || $ligne->confirmed_on < $ligne->declared_on => 'accord_incoherent',
                default => null,
            };
            if ($motif !== null) {
                $this->isoler('campus_fees', $ligne->id, $motif, $rapport, $ecarts);

                continue;
            }

            $frais[] = [...(array) $ligne, ...$this->dates($ligne->created_at)];
        }

        return $frais;
    }

    /** @return array{created_at:?string,updated_at:null,retired_at:null} */
    private function dates(?string $creation): array
    {
        return ['created_at' => CompteSupabase::horodatage($creation), 'updated_at' => null, 'retired_at' => null];
    }

    /** @param  list<array<string,mixed>>  $ecarts */
    private function isoler(string $table, string $id, string $motif, RapportDeReprise $rapport, array &$ecarts): void
    {
        $famille = CatalogueLu::FAMILLES[$table];
        $rapport->compter($famille.'.a_part');
        $rapport->signaler($famille.' à part, '.$motif, $id);
        $ecarts[] = [
            'id' => hash('sha256', $table.':'.$id), 'family' => $famille,
            'source_table' => 'public.'.$table, 'reason' => $motif,
            'source_record' => json_encode(['id' => $id], JSON_THROW_ON_ERROR),
        ];
    }
}
