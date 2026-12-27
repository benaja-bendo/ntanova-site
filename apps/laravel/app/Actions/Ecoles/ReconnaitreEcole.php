<?php

namespace App\Actions\Ecoles;

use App\Actions\Recherche\TexteRecherche;
use App\Actions\Recherche\Vocabulaire;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Avant de créer une école ou un site : les fiches déjà enregistrées qui lui ressemblent. Rien n'est fusionné ni refusé
 * d'office, une personne répond. Un numéro partagé est dit, jamais montré.
 *
 * @phpstan-type Cherchee array{nom:string, ville:?string, quartier:?string, libelle:?string, position:?array{latitude:float,longitude:float}, numeros:list<string>, ecole:?Institution}
 * @phpstan-type Proche array{site:Campus, raisons:list<string>, identique:bool, meme_ecole:bool, photo:?string}
 */
final class ReconnaitreEcole
{
    public const MAXIMUM = 5;

    /** Ce que l'écran envoie avec la réponse : les fiches montrées, et pourquoi aucune n'est la bonne. */
    public const REPONSE = ['reponse' => ['nullable', 'string', 'max:50'], 'raison' => ['nullable', 'string', 'max:200'],
        'vues' => ['nullable', 'array', 'max:20'], 'vues.*' => ['uuid']];

    /** En dessous, deux entrées peuvent être celles du même lieu. */
    public const METRES = 200;

    /** Ces mots sont dans presque tous les noms : ils ne distinguent aucune école. */
    public const MOTS_COMMUNS = ['ecole', 'groupe', 'complexe', 'scolaire', 'institut', 'centre', 'les', 'la', 'le', 'l', 'des', 'du', 'de', 'd', 'et'];

    /** Ceux-ci précisent une école, mais ne suffisent jamais à en rapprocher deux. */
    public const MOTS_DE_GENRE = ['college', 'lycee', 'maternelle', 'primaire', 'prive', 'privee', 'public', 'publique'];

    /**
     * @param  Cherchee  $cherchee
     * @param  bool  $publiques  pour un visiteur : une fiche qui n'est pas en ligne n'existe pas
     * @return list<Proche>
     */
    public function handle(array $cherchee, bool $publiques = false): array
    {
        $cle = self::cle($cherchee['ecole']->name ?? $cherchee['nom'], $cherchee['ville'], $cherchee['quartier'], $cherchee['libelle']);
        $mots = self::mots($cherchee['ecole']->name ?? $cherchee['nom']);
        $memesNumeros = $this->sitesAuNumero($cherchee['numeros']);
        $trouves = [];
        $sites = Campus::query()->join('institutions as ecole', 'ecole.id', '=', 'campuses.institution_id')->whereNull('ecole.deleted_at')
            ->when($publiques, fn ($q) => $q->publiques())->toBase()
            ->get(['campuses.id', 'institution_id', 'ecole.name', 'label', 'city', 'district', 'neighbourhood', 'latitude', 'longitude']);
        foreach ($sites as $site) {
            $metres = $cherchee['position'] === null || $site->latitude === null || $site->longitude === null ? null
                : LireReleve::metres($cherchee['position'], ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude]);
            $memeVille = self::memeLieu($cherchee['ville'], [$site->city]);
            $memeQuartier = $memeVille === false ? false : self::memeLieu($cherchee['quartier'], [$site->district, $site->neighbourhood]);
            $lieuPossible = $memeQuartier !== false;
            $memeEcole = $site->institution_id === $cherchee['ecole']?->id;
            // Recalculée : une fiche reprise d'ailleurs n'a pas de clé enregistrée, et un nom corrigé la laisse périmée.
            $identique = self::cle($site->name, $site->city, $site->district, $site->label) === $cle;
            $proche = $metres !== null && $metres < self::METRES;
            $memeNumero = in_array($site->id, $memesNumeros, true);
            $nom = $memeEcole ? null : self::ressemblance($mots, self::mots($site->name), [$site->city, $site->district, $site->neighbourhood]);
            $parLeNom = match (true) {
                // Un site de plus se compare aux autres sites de son école par le lieu : leur nom est toujours le même.
                $memeEcole => $lieuPossible && ($metres === null || $proche),
                $cherchee['ecole'] !== null => $nom !== null && $memeVille !== false,
                default => $nom === 'même nom' || ($nom !== null && $memeVille !== false),
            };
            if (! $identique && ! $parLeNom && ! $proche && ! $memeNumero) {
                continue;
            }
            $trouves[$site->id] = [
                'raisons' => array_values(array_filter([
                    $nom,
                    match (true) {
                        $memeQuartier === true => 'même quartier',
                        $memeVille === true => 'même ville',
                        default => null,
                    },
                    $proche ? 'à '.LireReleve::distance($metres) : null,
                    $memeNumero ? 'même numéro' : null,
                ])),
                'identique' => $identique,
                'meme_ecole' => $memeEcole,
                'poids' => 16 * (int) $identique + 8 * (int) $memeNumero + 4 * (int) ($nom === 'même nom') + 3 * (int) $proche
                    + 2 * (int) ($nom === 'nom proche') + 2 * (int) ($memeVille === true) + (int) ($memeQuartier === true),
            ];
        }
        uasort($trouves, fn (array $a, array $b): int => $b['poids'] <=> $a['poids']);
        $trouves = array_slice($trouves, 0, self::MAXIMUM, true);

        return $trouves === [] ? [] : $this->presenter($trouves);
    }

    /**
     * Les lieux d'une école, avec de quoi les distinguer d'un autre : l'adresse, la distance, la photo. Aucun n'est désigné comme le même.
     *
     * @return list<Proche>
     */
    public function lieux(Institution $ecole, Campus $compare): array
    {
        $position = fn (Campus $site): ?array => $site->latitude === null || $site->longitude === null ? null : ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude];
        $ici = $position($compare);
        $lieux = [];
        foreach ($ecole->campuses()->whereKeyNot($compare->id)->orderBy('public_number')->orderBy('id')->limit(self::MAXIMUM)->get() as $site) {
            $la = $position($site);
            $lieux[$site->id] = ['raisons' => [$ici && $la ? 'à '.LireReleve::distance(LireReleve::metres($ici, $la)).' de ce lieu' : 'distance inconnue : une position manque'],
                'identique' => false, 'meme_ecole' => false, 'poids' => 0];
        }

        return $lieux === [] ? [] : $this->presenter($lieux);
    }

    /**
     * Le contrôle de l'envoi, dans la transaction qui crée : les créations passent une par une, et une réponse ne vaut que
     * pour les fiches que la personne a vues.
     *
     * @param  Cherchee  $cherchee
     * @param  array<string,mixed>  $champs
     * @return list<Proche> ce que la personne a écarté
     */
    public function exiger(array $cherchee, array $champs): array
    {
        self::attendreSonTour();
        $proches = $this->handle($cherchee);
        if ($proches === []) {
            return [];
        }
        $liste = array_map(self::resume(...), $proches);
        if (array_filter(array_column($proches, 'identique'))) {
            $refus = 'Un site identique existe déjà pour cet établissement et ce lieu.';
            throw ValidationException::withMessages(['nom' => $refus, 'reponse' => [$refus, ...$liste]]);
        }
        $vues = array_diff(array_map(fn (array $proche): string => $proche['site']->id, $proches), (array) ($champs['vues'] ?? []));
        if (($champs['reponse'] ?? null) !== 'autre' || $vues !== []) {
            throw ValidationException::withMessages(['reponse' => ['Rien n’est créé : compare d’abord avec '
                .Enseignement::nombre(count($proches), 'fiche déjà enregistrée', 'fiches déjà enregistrées').', puis réponds.', ...$liste]]);
        }
        $raison = Str::squish((string) ($champs['raison'] ?? ''));
        if (mb_strlen($raison) < 3) {
            throw ValidationException::withMessages(['raison' => 'Dites en quelques mots pourquoi ce n’est pas la même.']);
        }
        if (str_contains($raison, '@') || preg_match('/\d(?:[\s.\-\/()]*\d){8,}/', $raison) === 1) {
            throw ValidationException::withMessages(['raison' => 'Cette raison reste dans l’historique : n’y écris ni numéro ni adresse e-mail.']);
        }

        return $proches;
    }

    /** Les créations passent une par une, jusqu'à la fin de la transaction. */
    public static function attendreSonTour(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', ['creation-ecole']);
    }

    /**
     * « C'est la même » ou « Un autre lieu de cette école » : la personne part ailleurs, rien ne se crée ici.
     *
     * @return array{geste:string, site:Campus}|null
     */
    public static function choix(mixed $reponse): ?array
    {
        [$geste, $id] = explode(':', is_string($reponse) ? $reponse : '', 2) + [1 => ''];

        return in_array($geste, ['meme', 'site'], true) && Str::isUuid($id)
            ? ['geste' => $geste, 'site' => Campus::query()->whereHas('institution')->with('institution')->findOrFail($id)] : null;
    }

    /** @param list<Proche> $proches */
    public function tracer(User $acteur, Campus $site, array $proches, string $raison): void
    {
        if ($proches !== []) {
            activity('ecoles')->causedBy($acteur)->performedOn($site)->event('ecole_distincte')
                ->withProperties(['raison' => Str::squish($raison), 'fiches' => array_map(fn (array $proche): string => $proche['site']->id, $proches)])
                ->log('Créé malgré une ressemblance');
        }
    }

    /** Deux saisies de même nom au même lieu ont la même clé : la base n'en garde qu'une. */
    public static function cle(string $nom, ?string $ville, ?string $quartier, ?string $libelle): string
    {
        return hash('sha256', implode('|', array_map(fn (?string $v): string => Str::slug($v ?? ''), [$nom, $ville, $quartier, $libelle])));
    }

    /** « École des Tourterelles · Tié-Tié, Pointe-Noire · nº 700002 · en ligne ».
     * @param  Proche  $proche
     */
    public static function resume(array $proche): string
    {
        $site = $proche['site'];

        return implode(' · ', array_filter([$site->institution?->name, $site->displayName(), $site->label ? $site->city : null,
            $site->public_number ? 'nº '.$site->public_number : null, self::etat($site)]));
    }

    public static function etat(Campus $site): string
    {
        return $site->publication === Publication::Publiee ? 'en ligne' : $site->publication->libelle();
    }

    /** Les mots qui distinguent un nom, écrits simplement et sans ordre. « École » seul garde ce qu'il a.
     * @return list<string>
     */
    private static function mots(string $nom): array
    {
        static $communs = array_map(Vocabulaire::simplifier(...), self::MOTS_COMMUNS);
        $tous = array_values(array_unique(array_map(Vocabulaire::simplifier(...), array_filter(explode(' ', TexteRecherche::normaliser($nom)), filled(...)))));

        return array_values(array_diff($tous, $communs)) ?: $tous;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @param  list<?string>  $lieux  un nom de ville ou de quartier ne distingue pas deux écoles du même lieu
     */
    private static function ressemblance(array $a, array $b, array $lieux): ?string
    {
        [$court, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        foreach ($court as $mot) {
            if (! array_filter($long, fn (string $autre): bool => $mot === $autre
                || (strlen($mot) >= 5 && strlen($autre) >= 5 && ! preg_match('/\d/', $mot.$autre) && Vocabulaire::ecart($mot, $autre) === 1))) {
                return null;
            }
        }
        if (count($court) === count($long)) {
            return 'même nom';
        }
        $neutres = array_map(Vocabulaire::simplifier(...), [...self::MOTS_DE_GENRE, ...explode(' ', TexteRecherche::normaliser(implode(' ', array_filter($lieux))))]);

        return array_diff($court, $neutres) === [] ? null : 'nom proche';
    }

    /** Vrai ou faux si les deux lieux sont connus, nul sinon.
     * @param  list<?string>  $connus
     */
    private static function memeLieu(?string $dit, array $connus): ?bool
    {
        $simple = function (?string $lieu): string {
            $lieu = TexteRecherche::normaliser((string) $lieu);

            return TexteRecherche::normaliser(TexteRecherche::VILLES[$lieu][0] ?? $lieu);
        };
        $connus = array_filter(array_map($simple, $connus));

        return $simple($dit) === '' || $connus === [] ? null : in_array($simple($dit), $connus, true);
    }

    /** Les sites qui portent un de ces numéros sur leur fiche, ou dans un relevé qui leur est rattaché.
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private function sitesAuNumero(array $numeros): array
    {
        $numeros = array_values(array_filter(array_map(TelephoneCongo::normaliser(...), $numeros)));
        if ($numeros === []) {
            return [];
        }
        $sites = Campus::query()->whereIn('signboard_phone', $numeros)->orWhereIn('public_phone', $numeros)->pluck('id')->all();
        foreach (SchoolReport::query()->where('origin', 'relais')->whereNotNull('campus_id')->with('contacts')->get(['id', 'campus_id', 'evidence']) as $releve) {
            if (array_intersect($numeros, array_map(TelephoneCongo::normaliser(...), self::numeros($releve)))) {
                $sites[] = (string) $releve->campus_id;
            }
        }

        return array_values(array_unique($sites));
    }

    /** Le numéro lu sur l'enseigne et ceux de la direction. Ne charge pas les contacts sur le relevé : un écran les montrerait.
     * @return list<string>
     */
    public static function numeros(SchoolReport $releve): array
    {
        $contacts = $releve->relationLoaded('contacts') ? $releve->contacts : $releve->contacts()->get();

        return array_values(array_filter([$releve->evidence['numeroEnseigne'] ?? null, ...$contacts->map(fn ($contact) => $contact->details['whatsapp'] ?? null)], is_string(...)));
    }

    /**
     * La photo la plus parlante de chaque fiche, même en brouillon : celle de la page, sinon l'enseigne prise par un relais.
     *
     * @param  list<string>  $sites
     * @return array<string, ?string>
     */
    public function photos(array $sites): array
    {
        return array_column(array_map(fn (array $une): array => ['id' => $une['site']->id, 'photo' => $une['photo']],
            $this->presenter(array_fill_keys($sites, ['raisons' => [], 'identique' => false, 'meme_ecole' => false, 'poids' => 0]))), 'photo', 'id');
    }

    /**
     * @param  array<string,array{raisons:list<string>,identique:bool,meme_ecole:bool,poids:int}>  $trouves
     * @return list<Proche>
     */
    private function presenter(array $trouves): array
    {
        $photo = fn (string $colonne) => SchoolReportPhoto::query()->join('school_reports as releve', 'releve.id', '=', 'school_report_id')
            ->whereColumn('releve.campus_id', 'campuses.id')->where('role', 'signboard')->latest('taken_at')->limit(1)->select($colonne);
        $sites = Campus::query()->with('institution')->whereKey(array_keys($trouves))->select('campuses.*')->addSelect([
            'enseigne' => CampusMedia::query()->visibles()->select('public_code')->whereColumn('campus_id', 'campuses.id')
                ->whereIn('kind', CampusMedia::EN_TETE)->orderByDesc('kind')->limit(1),
            'photo_releve' => $photo('school_report_photos.id'), 'photo_rapport' => $photo('school_report_id'),
        ])->get()->keyBy('id');
        $proches = [];
        foreach ($trouves as $id => $trouve) {
            $site = $sites->get($id);
            if ($site === null) {
                continue;
            }
            unset($trouve['poids']);
            $proches[] = ['site' => $site, 'photo' => match (true) {
                $site->publication === Publication::Publiee && $site->public_number && $site->getAttribute('enseigne') !== null => route('annuaire.media', [$site->public_number, $site->getAttribute('enseigne'), 'vignette']),
                $site->getAttribute('photo_releve') !== null => route('admin.signalements.photo', [$site->getAttribute('photo_rapport'), $site->getAttribute('photo_releve')]),
                default => null,
            }] + $trouve;
        }

        return $proches;
    }
}
