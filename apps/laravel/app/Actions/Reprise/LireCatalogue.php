<?php

namespace App\Actions\Reprise;

use App\Enums\Publication;
use App\Exceptions\RepriseImpossible;
use Illuminate\Database\Connection;

/** Un identifiant de catalogue n'implique aucun droit d'accès. */
final class LireCatalogue
{
    public function __construct(private LireEnseignement $enseignement, private LireVitrine $vitrine, private LireImages $images) {}

    public function handle(Connection $source, RapportDeReprise $rapport, CopierImages $copies): CatalogueLu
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
        $tables = $this->enseignement->handle($source, $rapport, $sites, $ecarts);
        [$tables['campus_media'], $codes] = $this->images->handle($source, $rapport, $sites, $copies);
        $this->vitrine->handle($source, $rapport, $sites, $tables['campus_programs'], $codes);

        return new CatalogueLu($divisions, $etablissements, $sites, $numeros, $adresses, $ecarts, $tables);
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
        foreach ($source->table('public.institutions')->select('id', 'name', 'kind', 'created_at', 'updated_at',
            'acronym', 'founded_year', 'website_url', 'facebook_public')->selectRaw('case when facebook_public then facebook_url end as facebook_url')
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
                'acronym' => $ligne->acronym,
                'founded_year' => $ligne->founded_year,
                'website_url' => LireVitrine::lien($ligne->website_url),
                'facebook_public' => (bool) $ligne->facebook_public,
                'facebook_url' => LireVitrine::lien($ligne->facebook_url),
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
                'division_id', 'origin', 'neighbourhood', 'landmark', 'surveyed_at', 'public_number', 'slug', 'verification_state', 'verified_on', 'verified_role', 'school_declared_on', 'public_phone_agreed_on')
            ->selectRaw("to_jsonb(c)->>'trashed_at' as corbeille, to_jsonb(c)->>'position_source' as position_source")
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

            if ($ligne->public_number !== null && (! preg_match('/^[1-9][0-9]{5}$/D', (string) $ligne->public_number) || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $ligne->slug ?? ''))) {
                throw new RepriseImpossible('Adresse à vérifier avant reprise.');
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
                'label' => $ligne->label,
                'publication' => $publication->value,
                'private_status' => $publication === Publication::Retiree ? 'a_verifier' : 'ouvert',
                'retired_at' => CompteSupabase::horodatage($ligne->retired_at),
                'deleted_at' => CompteSupabase::horodatage($ligne->corbeille),
                'created_at' => CompteSupabase::horodatage($ligne->created_at),
                'updated_at' => CompteSupabase::horodatage($ligne->updated_at),
                'division_id' => $ligne->division_id,
                'department' => $lieux[1] ?? null,
                'city' => $lieux[2] ?? null,
                'district' => $lieux[3] ?? null,
                'neighbourhood' => $ligne->neighbourhood,
                'landmark' => $ligne->landmark,
                'longitude' => $ligne->longitude,
                'latitude' => $ligne->latitude,
                'origin' => $ligne->origin,
                'position_source' => $ligne->position_source,
                'source_publication' => $ligne->publication,
                // Historique Astro uniquement. La confirmation Laravel porte sur une édition précise.
                'astro_verification_state' => $ligne->verification_state,
                'astro_verified_on' => $ligne->verified_on,
                'astro_verified_role' => $ligne->verified_role,
                'astro_school_declared_on' => $ligne->school_declared_on,
                'astro_public_phone_agreed_on' => $ligne->public_phone_agreed_on,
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
        $resolutions = $source->table('public.public_campus_address_resolutions')
            ->select('address_path', 'kind', 'lookup_slug', 'target_number', 'target_slug')
            ->selectRaw('false as fusion')
            ->unionAll($source->table('public.public_campus_redirects')
                ->selectRaw("from_number::text, 'numerotee'::text, from_slug, to_number, to_slug, true"));
        $lignes = $source->query()->fromSub($resolutions, 'liens')->select('liens.*')
            ->selectRaw('count(*) over (partition by address_path) as total')
            ->orderBy('address_path')->orderBy('target_number')->orderBy('target_slug')->orderBy('kind')->orderBy('lookup_slug')->orderBy('fusion');

        foreach ($lignes->lazy(AnalyserLaSource::LOT) as $index => $ligne) {
            $rapport->compter('adresses.lus');
            $site = $parNumero[$ligne->target_number] ?? null;
            $depart = $parNumero[$ligne->address_path] ?? null;
            if ($ligne->total !== 1 || ! CatalogueLu::publie($site) || $site['public_slug'] !== $ligne->target_slug
                || ($ligne->fusion && ($depart === null || $depart['publication'] !== 'retiree' || $depart['public_slug'] !== $ligne->lookup_slug))
                || ! in_array($ligne->kind, ['numerotee', 'geographique'], true)
                || ! preg_match('~^[a-z0-9-]+(?:/[a-z0-9-]+)*$~D', $ligne->address_path ?? '')) {
                $rapport->compter('adresses.a_part');
                $ecarts[] = [
                    'id' => hash('sha256', $index.json_encode($ligne, JSON_THROW_ON_ERROR)),
                    'family' => 'adresses', 'reason' => $ligne->total > 1 ? 'ambiguite' : 'cible_incoherente',
                    'source_table' => $ligne->fusion ? 'public.public_campus_redirects' : 'public.public_campus_address_resolutions',
                    'source_record' => json_encode($ligne, JSON_THROW_ON_ERROR),
                ];

                continue;
            }

            // Le stockage d'un alias ne démontre pas qu'il atteint FicheController ou LieuController.
            $forme = $ligne->kind === 'geographique'
                ? '~^(?:congo|tie-tie|ngoyo)(?:/[a-z0-9-]+){1,6}$~D'
                : '~^(?:[a-z0-9-]+-)?[1-9][0-9]{5}$~D';
            if (! preg_match($forme, $ligne->address_path)) {
                $rapport->compter('adresses.hors_route');
                $rapport->signaler('ancienne adresse à vérifier avant bascule', $site['id']);
            }
            $adresses[] = [
                'id' => hash('sha256', $ligne->address_path), 'address_path' => $ligne->address_path,
                'kind' => $ligne->kind, 'campus_id' => $site['id'],
            ];
        }

        return [$adresses, $ecarts];
    }
}
