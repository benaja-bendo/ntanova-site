<?php

namespace App\Actions\Reprise;

use App\Enums\Publication;
use App\Exceptions\RepriseImpossible;
use App\Models\PageProposal;
use Illuminate\Database\Connection;

/** Un identifiant de catalogue n'implique aucun droit d'accès. */
final class LireCatalogue
{
    public function handle(Connection $source, RapportDeReprise $rapport): CatalogueLu
    {
        $divisions = $this->divisions($source);
        $etablissements = $this->etablissements($source, $rapport);
        $sites = $this->sites($source, $rapport, $etablissements, $divisions);
        $reserves = $source->table('public.campus_public_numbers')->orderBy('number')->pluck('number')->all();
        $numeros = array_values(array_unique([...$reserves, ...array_filter(array_column($sites, 'public_number'))]));
        sort($numeros);
        $rapport->compter('numeros.lus', count($numeros));
        $rapport->compter('divisions.lus', count($divisions));
        [$adresses, $ecarts] = $this->adresses($source, $rapport, $sites);

        return new CatalogueLu($divisions, $etablissements, $sites, $numeros, $adresses, $ecarts);
    }

    /** @return array<string,array<string,mixed>> */
    private function divisions(Connection $source): array
    {
        $divisions = [];
        foreach ($source->table('public.geo_divisions')->select('id', 'parent_id', 'level', 'kind', 'name', 'country_code', 'slug', 'path')
            ->orderBy('level')->orderBy('id')->lazy(AnalyserLaSource::LOT) as $ligne) {
            if ($ligne->level < 0 || $ligne->level > 4 || ($ligne->level === 0) !== ($ligne->parent_id === null)
                || ($ligne->parent_id !== null && ($divisions[$ligne->parent_id]['level'] ?? null) !== $ligne->level - 1)) {
                throw new RepriseImpossible('Hiérarchie géographique à vérifier avant reprise.');
            }
            $divisions[$ligne->id] = (array) $ligne;
        }

        return $divisions;
    }

    /** @return array<string,array<string,mixed>> */
    private function etablissements(Connection $source, RapportDeReprise $rapport): array
    {
        $etablissements = [];
        foreach ($source->table('public.institutions')->select('id', 'name', 'kind', 'created_at', 'updated_at')
            ->lazyById(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('etablissements.lus');
            if (trim((string) $ligne->name) === '' || mb_strlen($ligne->name) > 200) {
                $rapport->signaler('établissement non repris, nom invalide', $ligne->id);

                continue;
            }

            $etablissements[$ligne->id] = [
                'id' => $ligne->id,
                'name' => $ligne->name,
                'kind' => $ligne->kind ?? 'non_indique',
                'created_at' => CompteSupabase::horodatage($ligne->created_at),
                'updated_at' => CompteSupabase::horodatage($ligne->updated_at),
            ];
        }

        return $etablissements;
    }

    /**
     * @param  array<string,array<string,mixed>>  $etablissements
     * @param  array<string,array<string,mixed>>  $divisions
     * @return array<string,array<string,mixed>>
     */
    private function sites(Connection $source, RapportDeReprise $rapport, array $etablissements, array $divisions): array
    {
        $sites = [];
        $lignes = $source->table('public.campuses as c')
            ->select('id', 'institution_id', 'label', 'publication', 'retired_at', 'created_at', 'updated_at',
                'division_id', 'origin', 'neighbourhood', 'landmark', 'surveyed_at', 'public_number', 'slug')
            ->selectRaw("to_jsonb(c)->>'trashed_at' as corbeille, to_jsonb(c)->>'position_source' as position_source, coalesce(to_jsonb(c.shifts)::text,'[]') as horaires")
            ->selectRaw(self::coordonnees($source, 'campuses'));

        foreach ($lignes->lazyById(AnalyserLaSource::LOT) as $ligne) {
            $rapport->compter('sites.lus');
            $publication = $ligne->publication === 'prete' ? Publication::Brouillon : Publication::tryFrom((string) $ligne->publication);
            if ($publication === null || ! isset($etablissements[$ligne->institution_id])
                || ($ligne->label !== null && (trim($ligne->label) === '' || mb_strlen($ligne->label) > 120))
                || ($publication === Publication::Retiree && $ligne->retired_at === null)) {
                $rapport->signaler('site non repris, parent, libellé ou état à vérifier', $ligne->id);

                continue;
            }

            $horaires = json_decode($ligne->horaires, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($horaires) || ! array_is_list($horaires) || array_diff($horaires, array_keys(PageProposal::HORAIRES)) !== []
                || count($horaires) !== count(array_unique($horaires)) || ($ligne->public_number !== null && (! preg_match('/^[1-9][0-9]{5}$/D', (string) $ligne->public_number) || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $ligne->slug ?? '')))) {
                throw new RepriseImpossible('Adresse ou horaires à vérifier avant reprise.');
            }

            if ($ligne->publication === 'prete') {
                $rapport->compter('sites.prets_en_brouillon');
            }
            if ($ligne->corbeille !== null) {
                $rapport->signaler('site à la corbeille à la source, repris à la corbeille', $ligne->id);
            } elseif ($publication === Publication::Retiree) {
                $rapport->signaler('site retiré à qualifier avant ouverture privée', $ligne->id);
            }
            $lieux = [];
            for ($id = $ligne->division_id; $id !== null; $id = $divisions[$id]['parent_id']) {
                $division = $divisions[$id] ?? throw new RepriseImpossible('Division géographique absente.');
                $lieux[$division['level']] = $division['name'];
            }
            $sites[$ligne->id] = [
                'id' => $ligne->id,
                'institution_id' => $ligne->institution_id,
                'public_number' => $ligne->public_number,
                'public_slug' => $ligne->public_number === null ? null : $ligne->slug,
                'shifts' => $ligne->horaires,
                'label' => $ligne->label,
                'publication' => $publication->value,
                'private_status' => $publication === Publication::Retiree ? 'a_verifier' : 'ouvert',
                'retired_at' => CompteSupabase::horodatage($ligne->retired_at),
                'deleted_at' => CompteSupabase::horodatage($ligne->corbeille),
                'created_at' => CompteSupabase::horodatage($ligne->created_at),
                'updated_at' => CompteSupabase::horodatage($ligne->updated_at),
                'division_id' => $ligne->division_id,
                'city' => $lieux[2] ?? null,
                'district' => $lieux[3] ?? null,
                'neighbourhood' => $ligne->neighbourhood,
                'landmark' => $ligne->landmark,
                'longitude' => $ligne->longitude,
                'latitude' => $ligne->latitude,
                'origin' => $ligne->origin,
                'position_source' => $ligne->position_source,
                'source_publication' => $ligne->publication,
                'surveyed_at' => CompteSupabase::horodatage($ligne->surveyed_at),
            ];
        }

        return $sites;
    }

    /** Le jeu local utilise point et la copie historique geometry(Point,4326). */
    public static function coordonnees(Connection $source, string $table): string
    {
        $type = $source->table('information_schema.columns')->where('table_schema', 'public')
            ->where('table_name', $table)->where('column_name', 'position')->value('udt_name');

        return match ($type) {
            'point' => 'position[0] as longitude, position[1] as latitude',
            'geometry' => 'extensions.st_x(position) as longitude, extensions.st_y(position) as latitude',
            default => throw new RepriseImpossible('Type de position inconnu.'),
        };
    }

    /**
     * Une référence n'est publique que si la vue des anciennes adresses donne une seule cible cohérente.
     *
     * @param  array<string, array<string, mixed>>  $sites
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    private function adresses(Connection $source, RapportDeReprise $rapport, array $sites): array
    {
        $adresses = $ecarts = [];
        $parNumero = array_column($sites, null, 'public_number');
        $lignes = $source->table('public.public_campus_address_resolutions')
            ->select('address_path', 'kind', 'lookup_slug', 'target_number', 'target_slug')
            ->selectRaw('count(*) over (partition by address_path) as total')
            ->orderBy('address_path')->orderBy('target_number')->orderBy('target_slug')->orderBy('kind')->orderBy('lookup_slug');

        foreach ($lignes->lazy(AnalyserLaSource::LOT) as $index => $ligne) {
            $rapport->compter('adresses.lus');
            $site = $parNumero[$ligne->target_number] ?? null;
            if ($ligne->total !== 1 || $site === null || $site['public_slug'] !== $ligne->target_slug
                || $site['publication'] !== 'publiee' || $site['deleted_at'] !== null
                || ! in_array($ligne->kind, ['numerotee', 'geographique'], true)
                || ! preg_match('~^[a-z0-9-]+(?:/[a-z0-9-]+)*$~D', $ligne->address_path)) {
                $rapport->compter('adresses.a_part');
                $ecarts[] = [
                    'id' => hash('sha256', $index.json_encode($ligne, JSON_THROW_ON_ERROR)),
                    'family' => 'adresses', 'reason' => $ligne->total > 1 ? 'ambiguite' : 'cible_incoherente',
                    'source_table' => 'public.public_campus_address_resolutions',
                    'source_record' => json_encode($ligne, JSON_THROW_ON_ERROR),
                ];

                continue;
            }

            $adresses[] = [
                'id' => hash('sha256', $ligne->address_path), 'address_path' => $ligne->address_path,
                'kind' => $ligne->kind, 'campus_id' => $site['id'],
            ];
        }

        return [$adresses, $ecarts];
    }
}
