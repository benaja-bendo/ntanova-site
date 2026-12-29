<?php

namespace App\Actions\Referentiel;

use App\Actions\Recherche\TexteRecherche;
use App\Enums\Publication;
use App\Models\ExternalRegistryEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;

/**
 * Importe le référentiel général e-MEPPSA de manière idempotente, prudente et réversible :
 *  - exclut les « candidats libres » (centres d’examen, pas des écoles) ;
 *  - relie les correspondances fortes aux sites NTanova existants sans créer de doublon ;
 *  - place les doublons ambigus (« À arbitrer » / réserve) en quarantaine dans external_registry_entries ;
 *  - n’invente ni série de lycée (A/C/D), ni statut public/privé quand « Non précisé », ni point GPS.
 */
final class ImporterMeppsa
{
    /** Correspondance stricte des cycles accordés e-MEPPSA vers les cycles NTanova. */
    private const CYCLES = [
        'prescolaire' => 'maternelle',
        'primaire' => 'primaire',
        'college' => 'college',
        'lycee' => 'lycee',
    ];

    /** Statuts explicitement déclarés ; « Non précisé » reste toujours `non_indique`. */
    private const TYPES = [
        'public' => 'publique',
        'prive' => 'privee',
    ];

    /** Départements qui forment aussi une commune/ville unique au Congo-Brazzaville. */
    private const DEPARTEMENTS_VILLES = ['brazzaville', 'pointe-noire'];

    /**
     * @return array<string,int>
     */
    public function importer(
        string $fichier,
        ?string $correspondances = null,
        ?string $classification = null,
        string $dateInstantane = '2026-12-26',
        bool $ecrire = false,
    ): array {
        $entrees = $this->lireSource($fichier);
        [$liensForts, $codesAArbitrer] = $this->lireRapprochements($correspondances, $classification);

        $bilan = [
            'lus' => count($entrees),
            'deja_presents' => 0,
            'exclus_candidats_libres' => 0,
            'lies_existants' => 0,
            'mis_a_arbitrer' => 0,
            'importes' => 0,
            'cycles_crees' => 0,
        ];

        $executer = function () use ($entrees, $liensForts, $codesAArbitrer, $dateInstantane, &$bilan): void {
            $maintenant = now()->toDateTimeString();
            $divisions = $this->indexerDivisions();
            $dejaEnRegistre = DB::table('external_registry_entries')
                ->where('source', ExternalRegistryEntry::SOURCE_MEPPSA)
                ->pluck('id', 'external_code')
                ->all();
            $sitesParNumero = DB::table('campuses')
                ->whereNotNull('public_number')
                ->pluck('id', 'public_number')
                ->all();
            $nomsExistants = $this->indexerSitesExistants();
            $numerosPris = array_fill_keys(
                DB::table('campus_public_numbers')->pluck('number')->map(fn ($n) => (int) $n)->all(),
                true,
            );
            $curseurNumero = 300000;

            $lotRegistre = [];
            $lotLiens = [];
            $lotInstitutions = [];
            $lotCampuses = [];
            $lotCycles = [];
            $lotNumeros = [];

            foreach ($entrees as $ligne) {
                $code = trim((string) $ligne['code']);
                $nom = Str::squish((string) $ligne['name']);
                if ($code === '' || $nom === '') {
                    continue;
                }
                if (isset($dejaEnRegistre[$code])) {
                    $bilan['deja_presents']++;

                    continue;
                }

                $nomNorm = TexteRecherche::normaliser($nom);
                $deptBrut = Str::squish((string) ($ligne['departement'] ?? ''));
                $deptSlug = Str::slug($deptBrut);
                $divisionDept = $divisions['depts'][$deptSlug] ?? null;
                $deptNom = $divisionDept ? (string) $divisionDept->name : $deptBrut;

                $cyclesAccordes = $this->extraireCycles($ligne['cycles_accorde']);
                $cyclesFonctionnels = $this->extraireCycles($ligne['cycles_fonctionnel']);
                $entryId = (string) Str::uuid7();
                $ficheUrl = 'https://annuaire.meppsa.cg/etablissements/'.rawurlencode($code);

                $baseRegistre = [
                    'id' => $entryId,
                    'source' => ExternalRegistryEntry::SOURCE_MEPPSA,
                    'external_code' => $code,
                    'snapshot_date' => $dateInstantane,
                    'name' => mb_substr($nom, 0, 200),
                    'normalized_name' => mb_substr($nomNorm, 0, 200),
                    'department' => mb_substr($deptNom, 0, 80),
                    'circonscription' => $this->texteOptionnel($ligne['circonscription'] ?? null, 120),
                    'arrondissement' => $this->texteOptionnel($ligne['arrondissement'] ?? null, 120),
                    'quartier' => $this->texteOptionnel($ligne['quartier'] ?? null, 120),
                    'address' => $this->texteOptionnel($ligne['address'] ?? null, 255),
                    'school_type' => $this->texteOptionnel($ligne['type_etablissement'] ?? null, 40),
                    'zone' => $this->texteOptionnel($ligne['zone'] ?? null, 40),
                    'granted_cycles' => json_encode($cyclesAccordes, JSON_THROW_ON_ERROR),
                    'functional_cycles' => json_encode($cyclesFonctionnels, JSON_THROW_ON_ERROR),
                    'source_url' => $ficheUrl,
                    'raw_payload' => json_encode($ligne['raw'], JSON_THROW_ON_ERROR),
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ];

                // 1. Exclure les « candidats libres » (centres d'examen administratifs, pas des écoles).
                if (preg_match('/candidats?\s+libres?/iu', $nom)) {
                    $lotRegistre[] = $baseRegistre + ['status' => 'exclu_candidat_libre', 'campus_id' => null];
                    $bilan['exclus_candidats_libres']++;

                    continue;
                }

                // 2. Relier un match fort à son site NTanova existant sans créer de doublon.
                if (isset($liensForts[$code]) && isset($sitesParNumero[$liensForts[$code]['numero']])) {
                    $campusId = (string) $sitesParNumero[$liensForts[$code]['numero']];
                    $lotRegistre[] = $baseRegistre + ['status' => 'lie', 'campus_id' => $campusId];
                    $lotLiens[] = [
                        'id' => (string) Str::uuid7(),
                        'campus_id' => $campusId,
                        'external_registry_entry_id' => $entryId,
                        'source' => ExternalRegistryEntry::SOURCE_MEPPSA,
                        'external_code' => $code,
                        'match_type' => 'fort',
                        'confirmed_by' => null,
                        'confirmed_at' => null,
                        'revoked_at' => null,
                        'note' => mb_substr('Rapprochement '.$liensForts[$code]['classe'], 0, 300),
                        'created_at' => $maintenant,
                        'updated_at' => $maintenant,
                    ];
                    $bilan['lies_existants']++;

                    continue;
                }

                // 3. Isoler les doublons ambigus (« À arbitrer », réserve, ou homonyme exact déjà présent dans le même département).
                $cleHomonyme = $deptSlug.'|'.$nomNorm;
                if (isset($codesAArbitrer[$code]) || isset($nomsExistants[$cleHomonyme])) {
                    $lotRegistre[] = $baseRegistre + ['status' => 'a_arbitrer', 'campus_id' => null];
                    $bilan['mis_a_arbitrer']++;

                    continue;
                }

                // 4. Importer l'établissement distinct sans rien inventer (ni séries, ni statut inconnu, ni GPS).
                $institutionId = (string) Str::uuid7();
                $campusId = (string) Str::uuid7();
                $numero = $this->allouerNumero($numerosPris, $curseurNumero);
                $typeNorm = TexteRecherche::normaliser((string) ($ligne['type_etablissement'] ?? ''));
                $kind = self::TYPES[$typeNorm] ?? 'non_indique';

                [$divisionId, $city, $district] = $this->resoudreLocalisation(
                    $divisions,
                    $deptSlug,
                    $baseRegistre['arrondissement'],
                );

                $slugBase = Str::slug(mb_substr($nom, 0, 90)) ?: 'ecole';

                $lotInstitutions[] = [
                    'id' => $institutionId,
                    'name' => mb_substr($nom, 0, 200),
                    'kind' => $kind,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ];
                $lotCampuses[] = [
                    'id' => $campusId,
                    'institution_id' => $institutionId,
                    'public_number' => $numero,
                    'public_slug' => $slugBase,
                    'label' => null,
                    'publication' => Publication::Publiee->value,
                    'private_status' => 'ouvert',
                    'division_id' => $divisionId,
                    'department' => mb_substr($deptNom, 0, 80),
                    'city' => $city,
                    'district' => $district,
                    'neighbourhood' => $baseRegistre['quartier'] !== null ? mb_substr($baseRegistre['quartier'], 0, 100) : null,
                    'landmark' => $baseRegistre['address'] !== null ? mb_substr($baseRegistre['address'], 0, 280) : null,
                    'longitude' => null,
                    'latitude' => null,
                    'origin' => 'import',
                    'registry_source' => ExternalRegistryEntry::SOURCE_MEPPSA,
                    'position_source' => null,
                    'surveyed_at' => null,
                    'shifts' => '[]',
                    'teaching_languages' => '[]',
                    'facts' => '[]',
                    'contact_deadlines' => '[]',
                    'admissions' => '[]',
                    'accreditations' => '[]',
                    'posts' => '[]',
                    'openings' => '[]',
                    'class_sizes' => '[]',
                    'show_openings_public' => false,
                    'show_class_sizes_public' => false,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ];
                $lotNumeros[] = ['number' => $numero];

                foreach ($cyclesAccordes as $cycle) {
                    $lotCycles[] = [
                        'id' => (string) Str::uuid7(),
                        'campus_id' => $campusId,
                        'cycle' => $cycle,
                        'created_at' => $maintenant,
                        'updated_at' => null,
                        'retired_at' => null,
                    ];
                    $bilan['cycles_crees']++;
                }

                $lotRegistre[] = $baseRegistre + ['status' => 'importe', 'campus_id' => $campusId];
                $lotLiens[] = [
                    'id' => (string) Str::uuid7(),
                    'campus_id' => $campusId,
                    'external_registry_entry_id' => $entryId,
                    'source' => ExternalRegistryEntry::SOURCE_MEPPSA,
                    'external_code' => $code,
                    'match_type' => 'import_direct',
                    'confirmed_by' => null,
                    'confirmed_at' => null,
                    'revoked_at' => null,
                    'note' => null,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ];
                $nomsExistants[$cleHomonyme] = true;
                $bilan['importes']++;
            }

            foreach (array_chunk($lotInstitutions, 500) as $lot) {
                DB::table('institutions')->insert($lot);
            }
            foreach (array_chunk($lotCampuses, 250) as $lot) {
                DB::table('campuses')->insert($lot);
            }
            foreach (array_chunk($lotNumeros, 500) as $lot) {
                DB::table('campus_public_numbers')->insertOrIgnore($lot);
            }
            foreach (array_chunk($lotCycles, 500) as $lot) {
                DB::table('campus_cycles')->insert($lot);
            }
            foreach (array_chunk($lotRegistre, 250) as $lot) {
                DB::table('external_registry_entries')->insert($lot);
            }
            foreach (array_chunk($lotLiens, 500) as $lot) {
                DB::table('campus_external_links')->insert($lot);
            }
        };

        DB::beginTransaction();
        try {
            $executer();
            if ($ecrire) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $bilan;
    }

    /**
     * Retire proprement les établissements créés par l'import e-MEPPSA sans toucher aux écoles NTanova.
     *
     * @return array{campuses:int,institutions:int,entrees:int}
     */
    public function retirer(bool $ecrire = false): array
    {
        $bilan = ['campuses' => 0, 'institutions' => 0, 'entrees' => 0];

        DB::beginTransaction();
        try {
            $campusIds = DB::table('campuses')
                ->where('registry_source', ExternalRegistryEntry::SOURCE_MEPPSA)
                ->pluck('id')
                ->all();
            $institutionIds = $campusIds === [] ? [] : DB::table('campuses')
                ->whereIn('id', $campusIds)
                ->distinct()
                ->pluck('institution_id')
                ->all();

            $bilan['entrees'] = DB::table('external_registry_entries')
                ->where('source', ExternalRegistryEntry::SOURCE_MEPPSA)
                ->delete();

            if ($campusIds !== []) {
                foreach (array_chunk($campusIds, 500) as $lot) {
                    DB::table('campus_cycles')->whereIn('campus_id', $lot)->delete();
                    DB::table('campus_aliases')->whereIn('campus_id', $lot)->delete();
                    $bilan['campuses'] += DB::table('campuses')->whereIn('id', $lot)->delete();
                }
            }

            if ($institutionIds !== []) {
                // Supprime uniquement les établissements qui n'ont plus aucun autre site (ex. site NTanova natif).
                foreach (array_chunk($institutionIds, 500) as $lot) {
                    $orphelines = DB::table('institutions as i')
                        ->whereIn('i.id', $lot)
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('campuses as c')->whereColumn('c.institution_id', 'i.id'))
                        ->pluck('i.id')
                        ->all();
                    if ($orphelines !== []) {
                        $bilan['institutions'] += DB::table('institutions')->whereIn('id', $orphelines)->delete();
                    }
                }
            }

            if ($ecrire) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $bilan;
    }

    /**
     * @return list<array{code:string,name:string,departement:?string,circonscription:?string,arrondissement:?string,quartier:?string,address:?string,type_etablissement:?string,zone:?string,cycles_accorde:list<string>,cycles_fonctionnel:list<string>,raw:array<string,mixed>}>
     */
    private function lireSource(string $fichier): array
    {
        if (! is_file($fichier)) {
            throw new InvalidArgumentException("Fichier source introuvable : {$fichier}");
        }

        if (str_ends_with(strtolower($fichier), '.sqlite')) {
            return $this->lireSqlite($fichier);
        }

        $contenu = file_get_contents($fichier);
        if ($contenu === false) {
            throw new InvalidArgumentException("Impossible de lire : {$fichier}");
        }
        $donnees = json_decode($contenu, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($donnees)) {
            throw new InvalidArgumentException('Format JSON inattendu pour e-MEPPSA.');
        }

        $resultat = [];
        foreach ($donnees as $item) {
            if (! is_array($item)) {
                continue;
            }
            $loc = is_array($item['location'] ?? null) ? $item['location'] : [];
            $accorde = [];
            $fonctionnel = [];
            foreach (($item['cycles'] ?? []) as $cycle) {
                if (! is_array($cycle) || empty($cycle['name'])) {
                    continue;
                }
                if (! empty($cycle['accorde'])) {
                    $accorde[] = (string) $cycle['name'];
                }
                if (! empty($cycle['fonctionnel'])) {
                    $fonctionnel[] = (string) $cycle['name'];
                }
            }
            $resultat[] = [
                'code' => (string) ($item['code'] ?? ''),
                'name' => (string) ($item['name'] ?? ''),
                'departement' => isset($loc['departement']) ? (string) $loc['departement'] : null,
                'circonscription' => isset($loc['circonscription']) ? (string) $loc['circonscription'] : null,
                'arrondissement' => isset($loc['arrondissement']) ? (string) $loc['arrondissement'] : null,
                'quartier' => isset($loc['quartier']) ? (string) $loc['quartier'] : null,
                'address' => isset($loc['address']) ? (string) $loc['address'] : null,
                'type_etablissement' => isset($item['type_etablissement']) ? (string) $item['type_etablissement'] : null,
                'zone' => isset($item['zone']) ? (string) $item['zone'] : null,
                'cycles_accorde' => $accorde,
                'cycles_fonctionnel' => $fonctionnel,
                'raw' => $item,
            ];
        }

        return $resultat;
    }

    /**
     * @return list<array{code:string,name:string,departement:?string,circonscription:?string,arrondissement:?string,quartier:?string,address:?string,type_etablissement:?string,zone:?string,cycles_accorde:list<string>,cycles_fonctionnel:list<string>,raw:array<string,mixed>}>
     */
    private function lireSqlite(string $fichier): array
    {
        $pdo = new PDO('sqlite:'.$fichier, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cyclesParCode = [];
        foreach ($pdo->query('SELECT code, cycle, accorde, fonctionnel FROM cycles') ?: [] as $row) {
            if ((int) $row['accorde'] === 1) {
                $cyclesParCode[$row['code']]['accorde'][] = (string) $row['cycle'];
            }
            if ((int) $row['fonctionnel'] === 1) {
                $cyclesParCode[$row['code']]['fonctionnel'][] = (string) $row['cycle'];
            }
        }
        $resultat = [];
        foreach ($pdo->query('SELECT code, nom, departement, circonscription, arrondissement, quartier, adresse, type_ecole, zone FROM etablissements ORDER BY code') ?: [] as $row) {
            $code = (string) $row['code'];
            $resultat[] = [
                'code' => $code,
                'name' => (string) $row['nom'],
                'departement' => $row['departement'] !== null ? (string) $row['departement'] : null,
                'circonscription' => $row['circonscription'] !== null ? (string) $row['circonscription'] : null,
                'arrondissement' => $row['arrondissement'] !== null ? (string) $row['arrondissement'] : null,
                'quartier' => $row['quartier'] !== null ? (string) $row['quartier'] : null,
                'address' => $row['adresse'] !== null ? (string) $row['adresse'] : null,
                'type_etablissement' => $row['type_ecole'] !== null ? (string) $row['type_ecole'] : null,
                'zone' => $row['zone'] !== null ? (string) $row['zone'] : null,
                'cycles_accorde' => $cyclesParCode[$code]['accorde'] ?? [],
                'cycles_fonctionnel' => $cyclesParCode[$code]['fonctionnel'] ?? [],
                'raw' => [
                    'code' => $code,
                    'nom' => $row['nom'],
                    'departement' => $row['departement'],
                    'type_ecole' => $row['type_ecole'],
                ],
            ];
        }

        return $resultat;
    }

    /**
     * @return array{0:array<string,array{numero:int,classe:string}>,1:array<string,true>}
     */
    private function lireRapprochements(?string $correspondances, ?string $classification): array
    {
        $liensForts = [];
        $codesAArbitrer = [];

        if ($correspondances !== null && is_file($correspondances)) {
            foreach ($this->lireCsv($correspondances) as $ligne) {
                $code = trim((string) ($ligne['code'] ?? ''));
                $classe = trim((string) ($ligne['classe'] ?? ''));
                $ntanova = trim((string) ($ligne['ntanova'] ?? ''));
                if ($code === '') {
                    continue;
                }
                if (in_array($classe, ['Nom intégral', 'Nom intégral normalisé', 'Nom simplifié'], true)
                    && preg_match('/·\s*([1-9]\d{5})$/', $ntanova, $m)) {
                    $liensForts[$code] = ['numero' => (int) $m[1], 'classe' => $classe];
                } else {
                    $codesAArbitrer[$code] = true;
                }
            }
        }

        if ($classification !== null && is_file($classification)) {
            foreach ($this->lireCsv($classification) as $ligne) {
                $code = trim((string) ($ligne['code'] ?? ''));
                $classe = trim((string) ($ligne['classe'] ?? ''));
                if ($code === '') {
                    continue;
                }
                if (in_array($classe, ['À arbitrer', 'Relevé ou retrait à vérifier'], true)) {
                    $codesAArbitrer[$code] = true;
                    unset($liensForts[$code]);
                }
            }
        }

        return [$liensForts, $codesAArbitrer];
    }

    /** @return list<array<string,string>> */
    private function lireCsv(string $chemin): array
    {
        $flux = fopen($chemin, 'r');
        if ($flux === false) {
            return [];
        }
        try {
            $entetes = fgetcsv($flux, separator: ';', escape: '\\');
            if (! is_array($entetes)) {
                return [];
            }
            $entetes[0] = ltrim((string) $entetes[0], "\xEF\xBB\xBF");
            $lignes = [];
            while (($row = fgetcsv($flux, separator: ';', escape: '\\')) !== false) {
                if (count($row) !== count($entetes)) {
                    continue;
                }
                $lignes[] = array_combine($entetes, array_map(fn ($v) => (string) $v, $row));
            }

            return $lignes;
        } finally {
            fclose($flux);
        }
    }

    /**
     * @param  list<string>  $noms
     * @return list<string>
     */
    private function extraireCycles(array $noms): array
    {
        $cycles = [];
        foreach ($noms as $nom) {
            $norm = TexteRecherche::normaliser($nom);
            if (isset(self::CYCLES[$norm])) {
                $cycles[] = self::CYCLES[$norm];
            }
        }

        return array_values(array_unique($cycles));
    }

    /**
     * @return array{depts:array<string,object>,villes:array<string,object>,arrs:array<string,object>}
     */
    private function indexerDivisions(): array
    {
        $toutes = DB::table('geo_divisions')->get(['id', 'parent_id', 'level', 'name', 'slug'])->keyBy('id');
        $depts = $villes = $arrs = [];

        foreach ($toutes as $d) {
            $slug = Str::slug((string) $d->name);
            if ((int) $d->level === 1) {
                $depts[$slug] = $d;
            } elseif ((int) $d->level === 2) {
                $parent = $toutes[$d->parent_id] ?? null;
                $deptSlug = $parent ? Str::slug((string) $parent->name) : '';
                $villes[$deptSlug.'|'.$slug] = $d;
            } elseif ((int) $d->level === 3) {
                $ville = $toutes[$d->parent_id] ?? null;
                $dept = $ville ? ($toutes[$ville->parent_id] ?? null) : null;
                $deptSlug = $dept ? Str::slug((string) $dept->name) : '';
                $arrs[$deptSlug.'|'.$slug] = $d;
            }
        }

        return compact('depts', 'villes', 'arrs');
    }

    /**
     * @param  array{depts:array<string,object>,villes:array<string,object>,arrs:array<string,object>}  $divisions
     * @return array{0:?string,1:?string,2:?string} [division_id, city, district]
     */
    private function resoudreLocalisation(array $divisions, string $deptSlug, ?string $arrondissement): array
    {
        $arrSlug = $arrondissement !== null ? Str::slug($arrondissement) : '';
        if ($arrSlug !== '' && isset($divisions['arrs'][$deptSlug.'|'.$arrSlug])) {
            $arr = $divisions['arrs'][$deptSlug.'|'.$arrSlug];
            $ville = $divisions['villes'][$deptSlug.'|'.$deptSlug] ?? null;

            return [(string) $arr->id, $ville ? (string) $ville->name : null, (string) $arr->name];
        }
        if ($arrSlug !== '' && isset($divisions['villes'][$deptSlug.'|'.$arrSlug])) {
            $ville = $divisions['villes'][$deptSlug.'|'.$arrSlug];

            return [(string) $ville->id, (string) $ville->name, null];
        }
        if (in_array($deptSlug, self::DEPARTEMENTS_VILLES, true) && isset($divisions['villes'][$deptSlug.'|'.$deptSlug])) {
            $ville = $divisions['villes'][$deptSlug.'|'.$deptSlug];

            return [(string) $ville->id, (string) $ville->name, null];
        }
        if (isset($divisions['depts'][$deptSlug])) {
            return [(string) $divisions['depts'][$deptSlug]->id, null, null];
        }

        return [null, null, null];
    }

    /** @return array<string,true> */
    private function indexerSitesExistants(): array
    {
        $existants = [];
        $lignes = DB::table('campuses as c')
            ->join('institutions as i', 'i.id', '=', 'c.institution_id')
            ->whereNull('c.deleted_at')
            ->get(['i.name', 'c.department', 'c.city']);

        foreach ($lignes as $l) {
            $deptSlug = Str::slug((string) ($l->department ?: $l->city));
            $nomNorm = TexteRecherche::normaliser((string) $l->name);
            if ($deptSlug !== '' && $nomNorm !== '') {
                $existants[$deptSlug.'|'.$nomNorm] = true;
            }
        }

        return $existants;
    }

    /** @param array<int,true> $pris */
    private function allouerNumero(array &$pris, int &$curseur): int
    {
        while (isset($pris[$curseur])) {
            $curseur++;
        }
        $numero = $curseur;
        $pris[$numero] = true;
        $curseur++;

        return $numero;
    }

    private function texteOptionnel(?string $valeur, int $max): ?string
    {
        if ($valeur === null) {
            return null;
        }
        $propre = Str::squish($valeur);

        return $propre === '' ? null : mb_substr($propre, 0, $max);
    }
}
