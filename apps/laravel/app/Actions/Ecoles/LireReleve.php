<?php

namespace App\Actions\Ecoles;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\SchoolReport;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ce qu'un relais a relevé, avec les mots de la fiche d'une école.
 * Ce qui manque ou ne se comprend pas reste « non relevé » : rien n'est deviné.
 *
 * @phpstan-type Position array{latitude:float,longitude:float}
 * @phpstan-type Releve array{
 *     visite_type:string, nom:?string, type:?string, sigle:?string, repere:?string, niveaux:list<string>, equipements:array<string,string>,
 *     position:?Position, precision:?float, pris_le:?CarbonImmutable, visite:?CarbonImmutable, jour:string, source:string,
 *     enseigne:?string, formations:list<array{titre:string,texte:string}>, notes:array<string,string>, manques:list<string>,
 *     site_id:?string, ecole_id:?string, corrige:?SchoolReport, enseigne_reprise:?string, avant:?array<string,mixed>
 * }
 */
final class LireReleve
{
    public const VISITES = ['releve' => 'Relevé initial', 'correction' => 'Correction', 'contre_visite' => 'Nouvelle visite'];

    private const DIRECTION = ['vue' => 'Rencontrée', 'absente' => 'Absente', 'refus' => 'N’a pas souhaité répondre'];

    private const ANCIEN = ['id', 'relay_id', 'sign_name', 'campus_id', 'latitude', 'longitude', 'accuracy_m', 'taken_at'];

    /** Au-delà, l'école connue la plus proche ne dit plus rien de la ville. */
    public const METRES_VILLE = 5000;

    /** @var array<string, ?SchoolReport> Les relevés repris par une correction, déjà lus. */
    private array $repris = [];

    /** @var array<string, ?object> Les mêmes, dans l'ancien système. */
    private array $anciens = [];

    /** @var ?Collection<int, Campus> */
    private ?Collection $situees = null;

    /**
     * Une liste de relevés : ce que leurs corrections reprennent se lit en une fois, étage par étage.
     *
     * @param  Collection<int, SchoolReport>  $items
     */
    public function precharger(Collection $items): void
    {
        for ($etage = 0; $etage < 5 && $items->isNotEmpty(); $etage++) {
            $cles = $items->filter(fn (SchoolReport $item): bool => ($item->evidence['type'] ?? null) === 'correction')
                ->mapWithKeys(fn (SchoolReport $item): array => [$item->author_id.'.'.$this->identifiant($item->evidence['corrigeReleveId'] ?? null) => $this->identifiant($item->evidence['corrigeReleveId'] ?? null)])
                ->filter()->diffKeys($this->repris);
            if ($cles->isEmpty()) {
                return;
            }
            $trouves = SchoolReport::query()->where('origin', 'relais')->whereIn('request_id', $cles->values())->get()->keyBy(fn (SchoolReport $lu): string => $lu->author_id.'.'.$lu->request_id);
            $perdus = $cles->diffKeys($trouves);
            $anciens = $perdus->isEmpty() ? collect() : DB::table('field_submissions')->whereIn('id', $perdus->values())->get(self::ANCIEN)->keyBy(fn (object $lu): string => $lu->relay_id.'.'.$lu->id);
            foreach ($cles->keys() as $cle) {
                $this->repris[$cle] = $trouves->get($cle);
                $this->anciens[$cle] = $anciens->get($cle);
            }
            $items = $trouves->values();
        }
    }

    /**
     * Une correction ne redonne ni la position, ni le sigle, ni les équipements, et n'est pas une visite :
     * ils viennent du relevé qu'elle corrige.
     *
     * @return Releve
     */
    public function handle(SchoolReport $item, int $profondeur = 5): array
    {
        $preuve = $item->evidence;
        $visite = $this->cle($preuve['type'] ?? null, self::VISITES) ?? 'releve';
        $correction = $visite === 'correction';
        $corrige = $correction && $profondeur > 0 ? $this->corrige($item) : null;
        $avant = $corrige ? $this->handle($corrige, $profondeur - 1) : ($correction ? $this->ancienSysteme($item) : null);

        $prisLe = $item->origin === 'relais' ? $this->moment($preuve['prisLe'] ?? null) : null;
        $jourVisite = $correction ? $avant['visite'] ?? null : $prisLe;
        $position = $this->position($preuve['position'] ?? null);
        $lu = [
            'visite_type' => $visite,
            'nom' => $this->texte($item->school_name),
            'type' => $item->kind === 'non_indique' ? null : $item->kind,
            'sigle' => $this->texte($preuve['sigle'] ?? null) ?? $avant['sigle'] ?? null,
            'repere' => $this->texte($preuve['repere'] ?? null),
            'niveaux' => array_values(array_intersect(array_keys(Enseignement::CYCLES), $this->textes($preuve['niveaux'] ?? null))),
            'equipements' => $this->equipements($preuve) ?: $avant['equipements'] ?? [],
            'position' => $position ?? $avant['position'] ?? null,
            'precision' => $position ? $this->nombre($preuve['precisionM'] ?? null) : $avant['precision'] ?? null,
            'pris_le' => $prisLe,
            // Un téléphone mal réglé peut annoncer une visite à venir.
            'visite' => $jourVisite?->timezone('Africa/Brazzaville')->toDateString() > ContenuRubrique::jour() ? null : $jourVisite,
            'enseigne' => TelephoneCongo::lisible($this->texte($preuve['numeroEnseigne'] ?? null)) ?? $this->texte($preuve['numeroEnseigne'] ?? null),
            'formations' => $this->formations($preuve['formationsVues'] ?? null),
            'notes' => array_filter([
                'Direction' => self::DIRECTION[$this->texte($preuve['direction'] ?? null) ?? ''] ?? $this->texte($preuve['direction'] ?? null),
                'À repasser' => $this->texte($preuve['repasser'] ?? null),
                'Programme' => $this->texte($preuve['programme'] ?? null),
                'Formations indiquées' => $this->texte($preuve['programmesVus'] ?? null),
                'Remarque' => $this->texte($preuve['remarque'] ?? null),
            ]),
            'corrige' => $corrige,
            'enseigne_reprise' => $corrige ? null : $avant['nom'] ?? null,
            'avant' => $avant,
        ];
        $lu['jour'] = ($lu['visite'] ?? $prisLe ?? $item->created_at ?? now())->timezone('Africa/Brazzaville')->toDateString();
        $lu['source'] = $this->source($lu);
        $lu['site_id'] = $item->campus_id ?? $avant['site_id'] ?? $this->identifiant($preuve['doublonDe'] ?? null);
        $lu['ecole_id'] = $this->identifiant($preuve['autreSiteDe'] ?? null) ?? $avant['ecole_id'] ?? null;
        $lu['manques'] = array_keys(array_filter([
            'type' => $lu['type'] === null, 'niveaux' => $lu['niveaux'] === [], 'repère' => $lu['repere'] === null,
            'position' => $lu['position'] === null, 'date de visite' => $lu['visite'] === null,
            'équipements' => $lu['equipements'] === [], 'numéro sur l’enseigne' => $lu['enseigne'] === null,
        ]));

        return $lu;
    }

    /**
     * L'école connue la plus proche : elle aide à reconnaître un doublon et à proposer la ville.
     *
     * @param  Position  $position
     * @return array{site:Campus,metres:float}|null
     */
    public function plusProche(array $position, ?string $sauf = null): ?array
    {
        // Lues une fois : une liste de relevés les compare toutes.
        $this->situees ??= Campus::query()->active()->with('institution')->whereNotNull('latitude')->whereNotNull('longitude')->orderBy('id')->get()->toBase();
        $proche = null;
        foreach ($this->situees as $site) {
            $metres = self::metres($position, ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude]);
            if ($site->id !== $sauf && ($proche === null || $metres < $proche['metres'])) {
                $proche = ['site' => $site, 'metres' => $metres];
            }
        }

        return $proche;
    }

    /**
     * La même, pour un relevé : l'école à laquelle il est déjà rattaché ne lui est pas voisine.
     *
     * @param  Releve  $releve
     * @return array{site:Campus,metres:float}|null
     */
    public function ecoleProche(SchoolReport $item, array $releve): ?array
    {
        return $releve['position'] ? $this->plusProche($releve['position'], $item->campus_id ?? $releve['corrige']?->campus_id) : null;
    }

    /** @param Position $depart
     * @param  Position  $arrivee */
    public static function metres(array $depart, array $arrivee): float
    {
        [$lat1, $lat2] = [deg2rad($depart['latitude']), deg2rad($arrivee['latitude'])];
        $corde = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad($arrivee['longitude'] - $depart['longitude']) / 2) ** 2;

        return 2 * 6371000 * asin(min(1, sqrt($corde)));
    }

    public static function distance(float $metres): string
    {
        return $metres < 995 ? max(10, (int) round($metres, -1)).' m' : number_format($metres / 1000, 1, ',', ' ').' km';
    }

    /** « Eau », « Clôture absente ». */
    public static function equipement(string $cle, string $etat): string
    {
        return ContenuRubrique::EQUIPEMENTS[$cle].($etat === 'absent' ? ' absente' : '');
    }

    /** Le relevé que cette correction reprend. Un relais ne corrige que les siens. */
    private function corrige(SchoolReport $item): ?SchoolReport
    {
        $reference = $this->identifiant($item->evidence['corrigeReleveId'] ?? null);

        $cle = $item->author_id.'.'.$reference;
        if (array_key_exists($cle, $this->repris)) {
            return $this->repris[$cle];
        }

        return $reference === null ? null : SchoolReport::query()->where('origin', 'relais')->where('author_id', $item->author_id)
            ->whereKeyNot($item->id)->where('request_id', $reference)->first();
    }

    /** Un relevé repris de l'ancien système n'a gardé que son nom, son lieu et son école.
     * @return array<string,mixed>|null
     */
    private function ancienSysteme(SchoolReport $item): ?array
    {
        $reference = $this->identifiant($item->evidence['corrigeReleveId'] ?? null);
        $cle = $item->author_id.'.'.$reference;
        $ancien = match (true) {
            $reference === null => null,
            array_key_exists($cle, $this->anciens) => $this->anciens[$cle],
            default => DB::table('field_submissions')->where('relay_id', $item->author_id)->where('id', $reference)->first(self::ANCIEN),
        };

        return $ancien === null ? null : [
            'nom' => $ancien->sign_name, 'site_id' => $ancien->campus_id, 'visite' => $this->moment($ancien->taken_at),
            'position' => $this->position((array) $ancien), 'precision' => $this->nombre($ancien->accuracy_m),
        ];
    }

    /** « Relevé sur place du 22 décembre 2026 » : la source écrite dans les demandes et la première publication.
     * @param  array<string,mixed>  $lu
     */
    private function source(array $lu): string
    {
        $visite = Enseignement::date($lu['visite']);
        $prisLe = Enseignement::date($lu['pris_le']);

        return match (true) {
            $lu['visite_type'] === 'correction' && $visite && $prisLe => 'Relevé sur place du '.$visite.', corrigé le '.$prisLe,
            $lu['visite_type'] === 'correction' && $prisLe !== null => 'Correction du relais du '.$prisLe,
            $visite !== null => 'Relevé sur place du '.$visite,
            default => 'Relevé de terrain',
        };
    }

    /** Le relais coche ce qu'il voit. Seule la clôture peut être dite absente.
     * @param  array<string,mixed>  $preuve
     * @return array<string,string>
     */
    private function equipements(array $preuve): array
    {
        $vus = array_fill_keys(array_intersect(array_keys(ContenuRubrique::EQUIPEMENTS), $this->textes($preuve['vusSurPlace'] ?? null)), 'present');
        $cloture = ['oui' => 'present', 'non' => 'absent'][$this->texte($preuve['cloture'] ?? null) ?? ''] ?? null;

        return $cloture === null ? $vus : ['cloture' => $cloture] + $vus;
    }

    /** @return list<array{titre:string,texte:string}> */
    private function formations(mixed $vues): array
    {
        $formations = [];
        foreach (is_array($vues) ? $vues : [] as $vue) {
            $titre = $this->texte(is_array($vue) ? $vue['titre'] ?? $vue['intitule'] ?? null : $vue);
            if ($titre !== null) {
                $rythmes = array_intersect_key(Enseignement::RYTHMES, array_flip($this->textes(is_array($vue) ? $vue['rythmes'] ?? null : null)));
                $formations[] = ['titre' => $titre, 'texte' => implode(' · ', [$titre, ...$rythmes])];
            }
        }

        return $formations;
    }

    private function moment(mixed $valeur): ?CarbonImmutable
    {
        try {
            return is_string($valeur) && $valeur !== '' ? CarbonImmutable::parse($valeur)->utc() : null;
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** @return Position|null */
    private function position(mixed $valeur): ?array
    {
        $latitude = $this->nombre(is_array($valeur) ? $valeur['latitude'] ?? null : null);
        $longitude = $this->nombre(is_array($valeur) ? $valeur['longitude'] ?? null : null);

        return $latitude === null || $longitude === null ? null : compact('latitude', 'longitude');
    }

    private function nombre(mixed $valeur): ?float
    {
        return is_numeric($valeur) ? (float) $valeur : null;
    }

    private function texte(mixed $valeur): ?string
    {
        return is_string($valeur) && Str::squish($valeur) !== '' ? Str::squish($valeur) : null;
    }

    /** @return list<string> */
    private function textes(mixed $valeur): array
    {
        return is_array($valeur) ? array_values(array_filter($valeur, is_string(...))) : [];
    }

    private function identifiant(mixed $valeur): ?string
    {
        return is_string($valeur) && Str::isUuid($valeur) ? $valeur : null;
    }

    /** @param array<string,string> $liste */
    private function cle(mixed $valeur, array $liste): ?string
    {
        return is_string($valeur) && isset($liste[$valeur]) ? $valeur : null;
    }
}
