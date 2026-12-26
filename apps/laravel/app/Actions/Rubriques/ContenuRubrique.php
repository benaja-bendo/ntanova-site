<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\RenseignementsPublics;
use App\Actions\Reprise\GenererWebp;
use App\Actions\Reprise\LireVitrine;
use App\Enums\RubriquePublique;
use App\Exceptions\RepriseImpossible;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ContenuRubrique
{
    public const GENRES_MEDIA = [
        'logo' => 'Logo de l’établissement',
        'cover' => 'Photo de couverture',
        'gallery' => 'Photo de galerie',
    ];

    /** Le code de réponse d'une photo que l'école a déjà envoyée : ni une panne, ni une photo à corriger. */
    public const PHOTO_DEJA_ENVOYEE = 409;

    public const FORMATS_PHOTO = ['image/jpeg', 'image/png', 'image/webp'];

    /** Ce qui autorise NTanova à montrer une image. Une image trouvée en ligne n'a pas sa place ici. */
    /** Les noms lus à l'écran, repris tels quels dans les erreurs. */
    private const NOMS = [
        'identite' => ['label' => 'Nom du lieu', 'name' => 'Nom officiel', 'acronym' => 'Sigle', 'kind' => 'Statut', 'founded_year' => 'Année de fondation',
            'website_url' => 'Site web', 'facebook_url' => 'Page Facebook', 'facebook_public' => 'Afficher le lien Facebook sur la page publique'],
        'localisation' => ['city' => 'Ville', 'district' => 'Arrondissement', 'neighbourhood' => 'Quartier', 'landmark' => 'Repère écrit pour trouver l’entrée',
            'latitude' => 'Latitude', 'longitude' => 'Longitude', 'position_source' => 'Origine de la position'],
        'enseignement' => ['cycles' => 'Niveaux enseignés sur ce site', 'cycles.*' => 'Niveaux enseignés sur ce site', 'teaching_languages' => 'Langues d’enseignement',
            'teaching_languages.*' => 'Langues d’enseignement', 'shifts' => 'Horaires', 'shifts.*' => 'Horaires', 'curriculum_note' => 'Précision sur le programme', 'declared_on' => 'Date de déclaration'],
        'equipements' => ['equipements' => 'Équipements sur place', 'observed_on' => 'Date de déclaration'],
        'places_effectifs' => ['openings' => 'Disponibilité des places', 'class_sizes' => 'Effectifs par classe',
            'show_openings_public' => 'Afficher les disponibilités de places sur la page publique', 'show_class_sizes_public' => 'Afficher les tranches d’effectifs sur la page publique'],
        'mot_direction' => ['statement_body' => 'Mot de la direction', 'statement_stated_on' => 'Date de déclaration'],
        'photos' => ['kind' => 'Emplacement', 'subject' => 'Sujet de la vue', 'caption' => 'Légende', 'alt_text' => 'Description alternative', 'fichier' => 'Image'],
        'admissions' => ['school_year' => 'Année scolaire', 'where_to_apply' => 'Où déposer le dossier', 'on_site_only' => 'Dossiers reçus sur place uniquement', 'documents_text' => 'Pièces à fournir',
            'etapes' => 'Calendrier', 'rentrees' => 'Calendrier', 'declared_on' => 'Date de déclaration par l’école'],
        'agrements' => ['program_id' => 'Portée', 'kind' => 'Type de référence', 'custom_kind' => 'Précision', 'reference' => 'Référence exacte du document', 'evidence' => 'Preuve',
            'issued_on' => 'Date du document', 'source_label' => 'Autorité ou source', 'source_url' => 'Lien officiel'],
        'actualites' => ['kind' => 'Genre', 'title' => 'Titre', 'body' => 'Texte', 'published_on' => 'Date de publication', 'media_code' => 'Photo associée', 'media_caption' => 'Légende de la photo',
            'provided_by_school' => 'Qui signe cette actualité ?', 'accord_qui' => 'Qui', 'accord_canal' => 'Canal', 'accord_le' => 'Date d’accord'],
    ];

    public const DROITS_PHOTO = [
        'ntanova' => 'Prise par NTanova ou par un relais',
        'ecole' => 'Donnée par l’école pour sa page',
        'auteur' => 'Donnée par son auteur, qui accepte',
    ];

    /** En dessous, l'image serait floue : le petit côté, en pixels. */
    private const PETIT_COTE = ['logo' => 90, 'cover' => 400, 'gallery' => 300];

    public const SUJETS_MEDIA = [
        'batiment' => 'Bâtiment',
        'cour' => 'Cour',
        'classe' => 'Salle de classe',
        'laboratoire' => 'Laboratoire',
        'bibliotheque' => 'Bibliothèque',
        'sport' => 'Sport',
        'autre' => 'Autre vue',
    ];

    public const LANGUES = [
        'fr' => 'Français',
        'en' => 'Anglais',
        'es' => 'Espagnol',
        'de' => 'Allemand',
        'ar' => 'Arabe',
        'zh' => 'Chinois',
        'pt' => 'Portugais',
        'ln' => 'Lingala',
        'kg' => 'Kituba',
    ];

    private const RIEN_ANNONCE = 'plus rien d’annoncé';

    public const EQUIPEMENTS = [
        'electricite' => 'Électricité',
        'eau' => 'Eau',
        'cantine' => 'Cantine',
        'transport' => 'Transport scolaire',
        'bibliotheque' => 'Bibliothèque',
        'informatique' => 'Salle informatique',
        'terrain_sport' => 'Terrain de sport',
        'cloture' => 'Clôture',
        'toilettes' => 'Toilettes',
    ];

    public const ETATS_EQUIPEMENT = [
        'present' => 'Présent',
        'absent' => 'Absent',
        'non_precise' => 'Non précisé',
    ];

    /** Dans le formulaire des équipements : une ligne laissée telle quelle reste sur la page, celle-ci la quitte. */
    public const NE_PLUS_AFFICHER = 'retirer';

    /** Ce qu'une école écrit pour chaque annonce ; la date d'annonce, elle, suit toute seule. */
    private const ANNONCES = [
        'openings' => ['cycle', 'level_label', 'state', 'detail', 'expires_on'],
        'class_sizes' => ['cycle', 'level_label', 'band', 'detail'],
    ];

    public const ETATS_PLACES = [
        'disponibles' => 'Places disponibles',
        'peu' => 'Peu de places',
        'complet' => 'Complet',
        'autre' => 'Situation particulière',
    ];

    public const TRANCHES_EFFECTIFS = [
        'moins_de_20' => 'Moins de 20 élèves',
        '20_a_34' => '20 à 34 élèves',
        '35_a_49' => '35 à 49 élèves',
        '50_et_plus' => '50 élèves ou plus',
        'autre' => 'Effectif à préciser',
    ];

    public const ETAPES_ADMISSION = [
        'dossiers' => 'Dépôt des dossiers',
        'selection' => 'Concours ou entretien',
        'resultats' => 'Résultats',
        'rentree' => 'Rentrée',
    ];

    public const GENRES_AGREMENT = [
        'agrement' => 'Agrément',
        'autorisation_ouverture' => 'Autorisation d’ouverture',
        'reconnaissance' => 'Reconnaissance',
        'autre' => 'Autre référence',
    ];

    public const PREUVES_AGREMENT = [
        'document_vu' => 'Document vu',
        'dit_ecole' => 'Cité par l’école (document pas encore vu)',
    ];

    public const GENRES_ACTUALITE = [
        'evenement' => 'Événement',
        'rentree' => 'Rentrée',
        'inscription' => 'Inscriptions',
        'resultat' => 'Résultats',
        'information' => 'Information',
    ];

    public const CANAUX_ACCORD = [
        'whatsapp' => 'WhatsApp',
        'appel' => 'Appel',
        'sur_place' => 'Sur place',
        'fondateur' => 'Au fondateur',
        'autre' => 'Autre',
    ];

    public const FONCTIONS_ACCORD = [
        'directeur' => 'Direction',
        'fondateur' => 'Fondateur ou promoteur',
        'secretaire' => 'Secrétariat',
        'responsable' => 'Responsable de page',
        'autre' => 'Autre représentant',
    ];

    public const GALERIE_MAX = 12;

    public static function jour(): string
    {
        return now('Africa/Brazzaville')->toDateString();
    }

    /** @param array<string,mixed> $acte */
    public static function cleAgrement(array $acte): string
    {
        return substr(hash('sha256', json_encode([
            $acte['program_id'] ?? null,
            $acte['kind'] ?? null,
            $acte['custom_kind'] ?? null,
            $acte['reference'] ?? null,
            $acte['issued_on'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 24);
    }

    /** @param array<string,mixed> $article */
    public static function cleActualite(array $article): string
    {
        return substr(hash('sha256', json_encode([
            $article['published_on'] ?? null,
            $article['kind'] ?? null,
            $article['title'] ?? null,
            $article['body'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 24);
    }

    public static function lireMedia(Campus $site, string $id): CampusMedia
    {
        return CampusMedia::query()->actifs()
            ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->findOrFail($id);
    }

    /** @return list<string> */
    public static function numerosAffiches(Campus $site): array
    {
        $accord = PublicationAgreement::query()->where('campus_id', $site->id)
            ->where('section', RubriquePublique::Telephone)->affiches()->latest('agreed_at')->first();

        return array_values(array_filter(array_unique([
            TelephoneCongo::normaliser($accord?->payload['numero'] ?? null),
            TelephoneCongo::normaliser($site->public_phone),
            TelephoneCongo::normaliser($site->signboard_phone),
        ])));
    }

    /**
     * Les textes de la page où ce numéro reste écrit, une fois retiré.
     *
     * @return list<string>
     */
    public static function textesAvecNumero(Campus $site, string $numero): array
    {
        return array_keys(array_filter([
            'le repère' => $site->landmark, 'la présentation des cours' => $site->curriculum_note, 'le mot de la direction' => RenseignementsPublics::mot($site),
        ], fn (?string $texte): bool => TelephoneCongo::detecterDansTexte($texte, $numero)));
    }

    /**
     * `$surPlace` : ce qu'un relais a vu. La demande n'écrit que cela, avec la date de sa visite, et ne touche pas au reste de la rubrique.
     *
     * @param  array<string,mixed>  $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:?string,kind?:string,touche_commun?:bool}
     */
    public function validerEnregistrement(Campus $site, string $rubrique, array $champs, bool $parEcole, ?UploadedFile $fichier = null, bool $surPlace = false): array
    {
        // Un navigateur écrit chaque retour à la ligne sur deux caractères : un texte à la bonne longueur serait refusé.
        $champs = array_map(fn (mixed $champ): mixed => is_string($champ) ? str_replace("\r\n", "\n", $champ) : $champ, $champs);

        return match ($rubrique) {
            'identite' => $this->validerIdentite($site, $champs),
            'localisation' => $this->validerLocalisation($site, $champs, $parEcole, $surPlace),
            'enseignement' => $this->validerEnseignement($site, $champs, $parEcole, $surPlace),
            'equipements' => $this->validerEquipements($site, $champs, $surPlace),
            'places_effectifs' => $this->validerPlacesEffectifs($site, $champs),
            'mot_direction' => $this->validerMotDirection($champs),
            'photos' => $this->validerPhoto($site, $champs, $parEcole, $surPlace, $fichier),
            'admissions' => $this->validerAdmission($site, $champs),
            'agrements' => $this->validerAgrement($site, $champs, $parEcole),
            'actualites' => $this->validerActualite($site, $champs, $parEcole),
            default => abort(404),
        };
    }

    /**
     * @return array{payload:array<string,mixed>,target_key:string,kind?:string,touche_commun?:bool}
     */
    public function validerRetrait(Campus $site, string $rubrique, string $cible): array
    {
        if ($rubrique === 'photos') {
            $media = self::lireMedia($site, $cible);

            return [
                'target_key' => $media->id,
                'kind' => $media->kind,
                'touche_commun' => $media->kind === 'logo',
                'payload' => [
                    'media_id' => $media->id,
                    'kind' => $media->kind,
                    'public_code' => $media->public_code,
                    'caption' => $media->caption,
                    'subject' => $media->subject,
                ],
            ];
        }

        if ($rubrique === 'telephone') {
            $cibleNorm = TelephoneCongo::normaliser($cible);
            if ($cibleNorm === null || ! in_array($cibleNorm, self::numerosAffiches($site), true)) {
                throw ValidationException::withMessages([
                    'cible' => 'Ce numéro n’est pas celui de la page : il faut le numéro affiché aujourd’hui, avec +242 ou en 9 chiffres.',
                ]);
            }

            $mentionsTexte = [];
            foreach (['landmark' => $site->landmark, 'curriculum_note' => $site->curriculum_note, 'statement_body' => $site->statement_body] as $champ => $val) {
                if (TelephoneCongo::detecterDansTexte($val, $cibleNorm)) {
                    $mentionsTexte[] = $champ;
                }
            }

            return [
                'target_key' => $cibleNorm,
                'payload' => [
                    'numero' => $cibleNorm,
                    'inclut_enseigne' => TelephoneCongo::memesNumeros($site->signboard_phone, $cibleNorm),
                    'mentions_texte_libre' => $mentionsTexte,
                ],
            ];
        }

        if ($rubrique === 'mot_direction') {
            abort_unless(filled($site->statement_body), 404);

            return [
                'target_key' => 'mot',
                'touche_commun' => true,
                'payload' => ['avant' => ['statement_body' => $site->statement_body, 'statement_stated_on' => $site->statement_stated_on]],
            ];
        }

        if ($rubrique === 'admissions') {
            $trouvee = collect($site->admissions ?? [])->first(fn (array $a): bool => ($a['school_year'] ?? null) === $cible);
            abort_unless($trouvee !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouvee]];
        }

        if ($rubrique === 'agrements') {
            $trouve = collect($site->accreditations ?? [])->first(fn (array $a): bool => self::cleAgrement($a) === $cible);
            abort_unless($trouve !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouve]];
        }

        if ($rubrique === 'actualites') {
            $trouvee = collect($site->posts ?? [])->first(fn (array $p): bool => self::cleActualite($p) === $cible);
            abort_unless($trouvee !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouvee]];
        }

        abort(404);
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string,touche_commun:bool}
     */
    private function validerIdentite(Campus $site, array $champs): array
    {
        $ecole = $site->institution;
        $anneeMax = (int) now('Africa/Brazzaville')->year;
        $donnees = Validator::make($champs, [
            'label' => ['nullable', 'string', 'max:120'],
            'name' => ['nullable', 'string', 'max:160'],
            'acronym' => ['nullable', 'string', 'max:24'],
            'kind' => ['nullable', 'in:'.implode(',', array_keys(Enseignement::TYPES))],
            'founded_year' => ['nullable', 'integer', 'min:1850', 'max:'.$anneeMax],
            'website_url' => ['nullable', 'string', 'max:300'],
            'facebook_url' => ['nullable', 'string', 'max:300'],
            'facebook_public' => ['nullable', 'boolean'],
        ], [], self::noms('identite'))->validate();

        $siteLabel = array_key_exists('label', $champs) ? self::texteOuActuel($donnees['label'] ?? null, $site->label) : $site->label;

        $commun = [
            'name' => array_key_exists('name', $champs) ? (self::texteOuActuel($donnees['name'] ?? null, $ecole->name) ?? $ecole->name) : $ecole->name,
            'acronym' => array_key_exists('acronym', $champs) ? self::texteOuActuel($donnees['acronym'] ?? null, $ecole->acronym) : $ecole->acronym,
            'kind' => array_key_exists('kind', $champs) && filled($donnees['kind'] ?? null) ? $donnees['kind'] : $ecole->kind,
            'founded_year' => array_key_exists('founded_year', $champs)
                ? (filled($donnees['founded_year'] ?? null) ? (int) $donnees['founded_year'] : null)
                : $ecole->founded_year,
            'website_url' => array_key_exists('website_url', $champs) ? self::urlWeb($donnees['website_url'] ?? null, 'website_url') : $ecole->website_url,
            'facebook_url' => array_key_exists('facebook_url', $champs) ? self::urlHttps($donnees['facebook_url'] ?? null, 'facebook_url') : $ecole->facebook_url,
            'facebook_public' => array_key_exists('facebook_public', $champs) ? (bool) $donnees['facebook_public'] : (bool) $ecole->facebook_public,
        ];

        $avantCommun = [
            'name' => $ecole->name,
            'acronym' => $ecole->acronym,
            'kind' => $ecole->kind,
            'founded_year' => $ecole->founded_year,
            'website_url' => $ecole->website_url,
            'facebook_url' => $ecole->facebook_url,
            'facebook_public' => (bool) $ecole->facebook_public,
        ];

        $toucheCommun = $commun !== $avantCommun;

        return [
            'target_key' => 'identite',
            'touche_commun' => $toucheCommun,
            'payload' => [
                'apres' => ['label' => $siteLabel] + $commun,
                'touche_commun' => $toucheCommun,
            ],
            'evidence' => null,
        ];
    }

    public const SOURCES_POSITION = [
        'carte_en_ligne' => 'Position prise sur une carte en ligne',
        'ecole' => 'Position donnée par l’établissement',
        'relais' => 'Position relevée sur place',
    ];

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string}
     */
    private function validerLocalisation(Campus $site, array $champs, bool $parEcole = false, bool $surPlace = false): array
    {
        $donnees = Validator::make($champs, [
            'city' => ['required', 'string', 'max:120'],
            'district' => ['nullable', 'string', 'max:120'],
            'neighbourhood' => ['nullable', 'string', 'max:120'],
            'landmark' => ['nullable', 'string', 'max:250'],
            'latitude' => ['nullable', 'numeric', 'between:-6,5'],
            'longitude' => ['nullable', 'numeric', 'between:10,20'],
            'position_source' => ['nullable', 'in:'.implode(',', array_keys(self::SOURCES_POSITION))],
        ], [
            'city.required' => 'Il manque la ville ou la localité.',
            'latitude.between' => 'La latitude doit se situer en République du Congo (-6 à 5).',
            'longitude.between' => 'La longitude doit se situer en République du Congo (10 à 20).',
        ], self::noms('localisation'))->validate();

        $lat = isset($donnees['latitude']) && $donnees['latitude'] !== '' ? round((float) $donnees['latitude'], 6) : null;
        $lon = isset($donnees['longitude']) && $donnees['longitude'] !== '' ? round((float) $donnees['longitude'], 6) : null;
        if (($lat === null) !== ($lon === null)) {
            throw ValidationException::withMessages(['latitude' => 'La latitude et la longitude vont ensemble : il faut les deux, ou aucune.']);
        }

        $sourceParDefaut = $surPlace ? null : 'carte_en_ligne';
        if ($lat !== null && $lat === round((float) $site->latitude, 6) && $lon === round((float) $site->longitude, 6)) {
            // Renvoyée sans y toucher, la position garde sa précision et son origine.
            [$lat, $lon, $sourceParDefaut] = [$site->latitude, $site->longitude, $site->position_source];
        }
        $sourcePosition = $lat !== null ? ($parEcole ? 'ecole' : ($donnees['position_source'] ?? $sourceParDefaut)) : null;

        return [
            'target_key' => 'localisation',
            'payload' => [
                'apres' => [
                    'city' => self::texteOuActuel($donnees['city'], $site->city),
                    'district' => self::texteOuActuel($donnees['district'] ?? null, $site->district),
                    'neighbourhood' => self::texteOuActuel($donnees['neighbourhood'] ?? null, $site->neighbourhood),
                    'landmark' => self::texteOuActuel($donnees['landmark'] ?? null, $site->landmark),
                    'latitude' => $lat,
                    'longitude' => $lon,
                    'position_source' => $sourcePosition,
                ] + ($surPlace ? array_intersect_key($champs, ['located_at' => true, 'surveyed_at' => true]) : []),
            ],
            'evidence' => null,
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string}
     */
    private function validerEnseignement(Campus $site, array $champs, bool $parEcole, bool $surPlace = false): array
    {
        if ($parEcole) {
            // L'école a un seul chemin pour ses horaires (ProposerHoraires) : cette demande-ci n'en porte jamais.
            unset($champs['shifts']);
        }
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'cycles' => ['required', 'array', 'min:1'],
            'cycles.*' => ['required', 'string', 'in:'.implode(',', array_keys(Enseignement::CYCLES))],
            'teaching_languages' => ['nullable', 'array'],
            'teaching_languages.*' => ['string', 'in:'.implode(',', array_keys(self::LANGUES))],
            'shifts' => ['nullable', 'array'],
            'shifts.*' => ['string', 'in:'.implode(',', array_keys(PageProposal::HORAIRES))],
            'curriculum_note' => ['nullable', 'string', 'max:300'],
            'declared_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
        ], [
            'cycles.required' => 'Il faut au moins un cycle ou un niveau d’enseignement.',
            'declared_on.before_or_equal' => 'La date de déclaration ne peut pas être dans le futur.',
        ], self::noms('enseignement'))->validate();

        $cycles = array_values(array_unique($donnees['cycles']));
        $retires = array_diff($site->cycles()->actifs()->pluck('cycle')->all(), $cycles);
        if ($retires !== []) {
            $bloques = $site->programs()->actifs()->whereIn('cycle', $retires)->exists()
                || $site->fees()->actifs()->whereIn('cycle', $retires)->exists();
            if ($bloques) {
                throw ValidationException::withMessages([
                    'cycles' => 'Un cycle décoché a encore des formations ou des tarifs sur la page. Tant qu’ils y sont, il doit rester coché.',
                ]);
            }
        }

        if ($surPlace) {
            return ['target_key' => 'enseignement', 'payload' => ['apres' => ['cycles' => $cycles, 'declared_on' => $donnees['declared_on']]], 'evidence' => null];
        }

        $langues = array_values(array_unique($donnees['teaching_languages'] ?? []));

        return [
            'target_key' => 'enseignement',
            'payload' => [
                'apres' => [
                    'cycles' => $cycles,
                    'teaching_languages' => $langues,
                    'curriculum_note' => self::texteOuActuel($donnees['curriculum_note'] ?? null, $site->curriculum_note),
                    'declared_on' => $donnees['declared_on'],
                ] + ($parEcole ? [] : ['shifts' => array_values(array_unique($donnees['shifts'] ?? []))]),
            ],
            'evidence' => null,
        ];
    }

    /**
     * Les équipements du formulaire, avec ce que la page dit de chacun aujourd'hui.
     * Ceux que l'ancien site a nommés librement suivent la liste : ils se gardent et se retirent comme les autres.
     *
     * @return array<string,array{libelle:string,actuel:array<string,mixed>|null}>
     */
    public static function equipementsDuSite(Campus $site): array
    {
        $lignes = array_map(fn (string $libelle): array => ['libelle' => $libelle, 'actuel' => null], self::EQUIPEMENTS);
        foreach ($site->facts ?? [] as $fait) {
            $cle = self::cleEquipement($fait);
            $lignes[$cle] = ['libelle' => $lignes[$cle]['libelle'] ?? (string) ($fait['label'] ?? 'Équipement'), 'actuel' => $fait];
        }

        return $lignes;
    }

    /** @param array<string,mixed> $fait */
    public static function cleEquipement(array $fait): string
    {
        $cle = (string) ($fait['key'] ?? '');

        return array_key_exists($cle, self::EQUIPEMENTS) ? $cle : 'autre-'.substr(hash('sha256', $cle.'|'.($fait['label'] ?? '')), 0, 12);
    }

    /** Les fiches reprises de l'ancien site disent « oui » et « non ».
     * @param  array<string,mixed>  $fait
     */
    public static function etatConnu(array $fait): string
    {
        return ['oui' => 'present', 'non' => 'absent'][$fait['value'] ?? ''] ?? (string) ($fait['value'] ?? '');
    }

    /** La demande ne porte que ce qui change : un équipement laissé sur « Ne pas modifier » n'y figure pas.
     * @param  array<string,mixed>  $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string}
     */
    private function validerEquipements(Campus $site, array $champs, bool $surPlace = false): array
    {
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'equipements' => ['required', 'array'],
        ], [
            'observed_on.before_or_equal' => 'La date de déclaration ne peut pas être dans le futur.',
        ], self::noms('equipements'))->validate();

        $faits = $retires = $refus = [];
        foreach (self::equipementsDuSite($site) as $cle => ['libelle' => $libelle, 'actuel' => $actuel]) {
            $ligne = is_array($donnees['equipements'][$cle] ?? null) ? $donnees['equipements'][$cle] : [];
            $etat = self::textePropre($ligne['value'] ?? null);
            $note = self::textePropre($ligne['note'] ?? null);
            $memeNote = ! array_key_exists('note', $ligne) || $note === self::textePropre($actuel['note'] ?? null);
            if ($etat === null && $memeNote) {
                continue;
            }
            if ($etat === self::NE_PLUS_AFFICHER && $actuel !== null) {
                $retires[] = ['key' => $actuel['key'] ?? $cle, 'label' => $libelle];

                continue;
            }
            // Seule la précision change : l'état affiché reste.
            $etat ??= $actuel === null ? null : self::etatConnu($actuel);
            if ($etat === null) {
                $refus['equipements.'.$cle.'.value'] = 'Il manque un état pour « '.$libelle.' » : la précision seule ne suffit pas.';
            } elseif (! array_key_exists($etat, self::ETATS_EQUIPEMENT)) {
                $refus['equipements.'.$cle.'.value'] = 'État d’équipement invalide pour « '.$libelle.' ».';
            } elseif ($note !== null && mb_strlen($note) > 120 && ! $memeNote) {
                $refus['equipements.'.$cle.'.note'] = 'La précision pour « '.$libelle.' » doit rester sous 120 caractères.';
            }
            $faits[] = [
                'key' => $actuel['key'] ?? $cle,
                'label' => $libelle,
                'value' => $etat,
                'source' => $surPlace ? 'terrain' : null,
                'observed_on' => $donnees['observed_on'],
                'note' => $note,
            ];
        }

        if ($refus !== []) {
            throw ValidationException::withMessages($refus);
        }
        if ($faits === [] && $retires === []) {
            throw ValidationException::withMessages(['equipements' => 'Rien n’a changé : il manque un état pour au moins un équipement.']);
        }

        return [
            'target_key' => 'equipements',
            'payload' => ['apres' => ['facts' => $faits, 'retires' => $retires, 'observed_on' => $donnees['observed_on']]],
            'evidence' => null,
        ];
    }

    /** Les lignes affichées reviennent toutes dans le formulaire : une ligne ne quitte la page que cochée « Retirer » ou vidée.
     * @param  array<string,mixed>  $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string}
     */
    private function validerPlacesEffectifs(Campus $site, array $champs): array
    {
        $jour = self::jour();
        Validator::make($champs, ['openings' => ['nullable', 'array'], 'class_sizes' => ['nullable', 'array']], [], self::noms('places_effectifs'))->validate();
        $lignes = [];
        foreach (self::ANNONCES as $champ => $cles) {
            // Chaque ligne garde son rang dans le formulaire : le message tombe sous le bon champ.
            $lignes[$champ] = array_filter(
                array_values($champs[$champ] ?? []),
                fn (mixed $ligne): bool => is_array($ligne) && empty($ligne['retirer']) && array_filter(Arr::only($ligne, $cles), filled(...)) !== [],
            );
        }
        $cycle = ['required', Rule::in($site->cycles()->actifs()->pluck('cycle')->all())];
        $texte = ['nullable', 'string'];
        $annonce = ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$jour];
        $donnees = Validator::make($lignes + $champs, [
            'show_openings_public' => ['nullable', 'boolean'],
            'show_class_sizes_public' => ['nullable', 'boolean'],
            'openings' => ['array', 'max:20'],
            'openings.*.cycle' => $cycle,
            'openings.*.level_label' => [...$texte, 'max:80'],
            'openings.*.state' => ['required', Rule::in(array_keys(self::ETATS_PLACES))],
            'openings.*.detail' => [...$texte, 'max:160'],
            'openings.*.expires_on' => ['required', 'date_format:Y-m-d'],
            'openings.*.said_on' => $annonce,
            'class_sizes' => ['array', 'max:20'],
            'class_sizes.*.cycle' => $cycle,
            'class_sizes.*.level_label' => [...$texte, 'max:80'],
            'class_sizes.*.band' => ['required', Rule::in(array_keys(self::TRANCHES_EFFECTIFS))],
            'class_sizes.*.detail' => [...$texte, 'max:160'],
            'class_sizes.*.said_on' => $annonce,
        ], [
            '*.max' => 'Vingt annonces au plus.',
            '*.*.cycle.*' => 'Il manque un cycle proposé sur ce site.',
            '*.*.level_label.max' => 'Quatre-vingts caractères au plus.',
            '*.*.detail.max' => 'Cent soixante caractères au plus.',
            '*.*.said_on.*' => 'La date d’annonce ne peut pas être dans le futur.',
            'openings.*.state.*' => 'Il manque l’état des places.',
            'openings.*.expires_on.*' => 'Il manque la date jusqu’à laquelle cette annonce est valable.',
            'class_sizes.*.band.*' => 'Il manque une tranche d’effectif.',
        ], self::noms('places_effectifs'))->validate();

        $apres = [
            'show_openings_public' => (bool) ($donnees['show_openings_public'] ?? false),
            'show_class_sizes_public' => (bool) ($donnees['show_class_sizes_public'] ?? false),
        ];
        foreach (self::ANNONCES as $champ => $cles) {
            $enLigne = $site->$champ ?? [];
            // Sans cycle sur ce site, le formulaire ne montre pas les lignes : elles restent.
            $apres[$champ] = array_key_exists($champ, $champs) ? [] : $enLigne;
            foreach ($donnees[$champ] ?? [] as $rang => $saisie) {
                $ligne = self::annonce($saisie, $cles);
                $intacte = array_find($enLigne, fn (array $actuelle): bool => self::annonce($actuelle, $cles) === $ligne);
                if ($intacte !== null && ! isset($saisie['said_on'])) {
                    // Laissée telle quelle, elle garde sa date d'annonce.
                    $apres[$champ][] = $intacte;

                    continue;
                }
                $ligne['said_on'] = $saisie['said_on'] ?? $jour;
                if (isset($ligne['expires_on']) && $ligne['expires_on'] < $ligne['said_on']) {
                    throw ValidationException::withMessages([$champ.'.'.$rang.'.expires_on' => 'Cette date est passée : il faut aujourd’hui ou un jour à venir.']);
                }
                $apres[$champ][] = $ligne;
            }
            if ($apres[$champ] === []) {
                // Sans aucune ligne, la case n'a rien à montrer : elle ne change pas la page à elle seule.
                $apres['show_'.$champ.'_public'] = (bool) $site->{'show_'.$champ.'_public'};
            }
        }

        return ['target_key' => 'places_effectifs', 'payload' => ['apres' => $apres], 'evidence' => null];
    }

    /** Une ligne laissée telle qu'elle attendait garde sa date d'annonce ; une liste que le formulaire n'a pas montrée reste.
     * @param  array<string,mixed>  $apres
     * @param  array<string,mixed>  $champs
     * @param  array<string,mixed>  $attente
     * @return array<string,mixed>
     */
    public static function annoncesReprises(array $apres, array $champs, array $attente): array
    {
        foreach (self::ANNONCES as $champ => $cles) {
            $apres[$champ] = ! array_key_exists($champ, $champs) ? $attente[$champ] : array_map(
                fn (array $ligne): array => array_find($attente[$champ], fn (array $a): bool => self::annonce($a, $cles) === self::annonce($ligne, $cles)) ?? $ligne,
                $apres[$champ],
            );
        }

        return $apres;
    }

    /** @param array<string,mixed> $ligne
     * @param  list<string>  $cles
     * @return array<string,?string>
     */
    private static function annonce(array $ligne, array $cles): array
    {
        return array_combine($cles, array_map(fn (string $cle): ?string => self::textePropre($ligne[$cle] ?? null), $cles));
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string,touche_commun:bool}
     */
    private function validerMotDirection(array $champs): array
    {
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'statement_body' => ['required', 'string', 'max:600'],
            'statement_stated_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
        ], [
            'statement_body.required' => 'Il manque le mot de la direction (600 caractères au plus).',
            'statement_stated_on.before_or_equal' => 'La date de déclaration ne peut pas être dans le futur.',
        ], self::noms('mot_direction'))->validate();

        return [
            'target_key' => 'mot',
            'touche_commun' => true,
            'payload' => [
                'apres' => [
                    'statement_body' => trim($donnees['statement_body']),
                    'statement_stated_on' => $donnees['statement_stated_on'],
                ],
            ],
            'evidence' => null,
        ];
    }

    /** Le poids annoncé, en mégaoctets : jamais plus que ce que le serveur accepte vraiment. */
    public static function photoMo(): int
    {
        return (int) min(12, UploadedFile::getMaxFilesize() / 1024 ** 2);
    }

    /** @return array<string,string> */
    private static function noms(string $rubrique): array
    {
        return array_map(fn (string $nom): string => "« {$nom} »", self::NOMS[$rubrique]);
    }

    /** @return array{format:string,poids:string} Les mêmes mots avant l'envoi, dans le navigateur, et après. */
    public static function refusPhoto(): array
    {
        return [
            'format' => 'Ce fichier n’est pas une photo : il faut une image JPEG, PNG ou WebP.',
            'poids' => 'Cette photo est trop lourde : il faut une image de '.self::photoMo().' Mo au plus.',
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:?string,kind:string,touche_commun:bool}
     */
    private function validerPhoto(Campus $site, array $champs, bool $parEcole, bool $surPlace, ?UploadedFile $fichier): array
    {
        $donnees = Validator::make($champs + ['fichier' => $fichier], [
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_MEDIA))],
            'subject' => ['nullable', 'in:logo,'.implode(',', array_keys(self::SUJETS_MEDIA))],
            'caption' => ['nullable', 'string', 'max:160'],
            'alt_text' => ['nullable', 'string', 'max:160'],
            'droit' => [$parEcole ? 'exclude' : 'required', 'in:'.implode(',', array_keys(self::DROITS_PHOTO))],
            'source' => [$parEcole ? 'nullable' : 'required', 'string', 'max:200'],
            'controle_personnes' => ['accepted'],
            'fichier' => ['bail', 'required', 'file', 'max:'.self::photoMo() * 1024, 'mimetypes:'.implode(',', self::FORMATS_PHOTO)],
        ], [
            'kind.required' => 'Il manque l’emplacement de cette photo.',
            'droit.*' => 'Il manque la raison pour laquelle cette photo peut paraître.',
            'source.required' => 'Il manque l’origine de cette photo, par exemple « Envoyée par le directeur le 20 décembre ».',
            'controle_personnes.accepted' => 'Il manque la confirmation : aucun enfant ni personne reconnaissable n’apparaît, et la photo est autorisée.',
            'fichier.required' => 'Il faut une image JPEG, PNG ou WebP.',
            'fichier.uploaded' => 'La photo n’est pas arrivée en entier : il faut l’ajouter de nouveau, '.self::photoMo().' Mo au plus.',
            'fichier.max' => self::refusPhoto()['poids'],
            'fichier.mimetypes' => self::refusPhoto()['format'],
        ], self::noms('photos') + ['source' => $parEcole ? '« Origine de l’image »' : '« D’où elle vient »'])->validate();

        $kind = $donnees['kind'];
        if ($kind === 'gallery' && $site->media()->actifs()->where('kind', 'gallery')->count() >= self::GALERIE_MAX) {
            throw ValidationException::withMessages(['kind' => 'La galerie a déjà ses douze photos : il faut d’abord en retirer une.']);
        }

        $reel = $fichier?->getRealPath();
        if (! is_string($reel) || $reel === '') {
            throw ValidationException::withMessages(['fichier' => 'Fichier image illisible.']);
        }

        try {
            $preparee = (new GenererWebp)->handle($reel, CampusMedia::grandCote($kind));
        } catch (RepriseImpossible $e) {
            report($e);
            throw ValidationException::withMessages(['fichier' => 'Cette photo est abîmée ou trop grande : il faut une autre photo, ou la même en qualité normale.']);
        }
        ['width' => $largeur, 'height' => $hauteur] = $preparee;
        if (min($largeur, $hauteur) < self::PETIT_COTE[$kind]) {
            throw ValidationException::withMessages(['fichier' => "Cette image est trop petite ({$largeur} × {$hauteur} pixels) : elle serait floue. Il faut au moins ".self::PETIT_COTE[$kind].' pixels de côté.']);
        }

        $empreinte = hash('sha256', $preparee['image']);
        $this->refuserPhotoConnue($site, $kind, $empreinte);

        $cle = Str::uuid()->toString();
        $chemin = 'media/propositions/'.$cle.'.webp';
        $apercu = 'media/propositions/'.$cle.'-apercu.webp';
        $disque = Storage::disk('local');
        $disque->put($chemin, $preparee['image']);
        $disque->put($apercu, $preparee['apercu']);

        $caption = self::textePropre($donnees['caption'] ?? null);
        $alt = self::textePropre($donnees['alt_text'] ?? null);
        $source = self::textePropre($donnees['source'] ?? null);
        $subject = $kind === 'logo' ? 'logo' : (($donnees['subject'] ?? null) && $donnees['subject'] !== 'logo' ? $donnees['subject'] : 'autre');

        return [
            'kind' => $kind,
            'touche_commun' => $kind === 'logo',
            'target_key' => null,
            'payload' => [
                'apres' => [
                    'kind' => $kind,
                    'subject' => $subject,
                    'caption' => $caption,
                    'alt_text' => $alt,
                    'width' => $largeur,
                    'height' => $hauteur,
                ] + ($surPlace ? ['pris_le' => $champs['pris_le']] : []),
                'fichier' => [
                    'storage_path' => $chemin,
                    'thumb_path' => $apercu,
                    'sha256' => $empreinte,
                    'thumb_sha256' => hash('sha256', $preparee['apercu']),
                ],
            ],
            'evidence' => ['controle_personnes' => true, 'source' => $source] + (isset($donnees['droit']) ? ['droit' => $donnees['droit']] : [])
                + ($surPlace ? ['photo_releve' => $champs['photo_releve'], 'numero_enseigne' => $champs['numero_enseigne']] : []),
        ];
    }

    /** Deux appuis sur le même bouton, ou la même image choisie de nouveau, ne font ni deux demandes ni deux photos. */
    private function refuserPhotoConnue(Campus $site, string $genre, string $empreinte): void
    {
        $enLigne = CampusMedia::query()->actifs()->where('kind', $genre)->where('sha256', $empreinte)
            ->where(fn (Builder $q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))->exists();
        $enAttente = ! $enLigne && CampusSectionProposal::query()->aSuivre()->where('campus_id', $site->id)
            ->where('section', 'photos')->where('operation', 'enregistrer')->get()
            ->contains(fn (CampusSectionProposal $autre): bool => ($autre->payload['fichier']['sha256'] ?? null) === $empreinte
                && ($autre->payload['apres']['kind'] ?? null) === $genre);
        if ($enLigne || $enAttente) {
            throw ValidationException::withMessages(['fichier' => $enLigne ? 'Cette photo est déjà sur la page.' : 'Cette photo est déjà envoyée : elle attend plus bas, dans le suivi.'])
                ->status($enLigne ? 422 : self::PHOTO_DEJA_ENVOYEE);
        }
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:null,target_key:string}
     */
    private function validerAdmission(Campus $site, array $champs): array
    {
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'target_key' => ['nullable', 'string', 'max:30'],
            'school_year' => ['required', 'string', 'max:30', 'regex:/^\d{4}(?:-\d{4})?$/D'],
            'declared_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'where_to_apply' => ['nullable', 'string', 'max:300'],
            'on_site_only' => ['nullable', 'boolean'],
            'documents_text' => ['nullable', 'string', 'max:2000'],
            'etapes' => ['nullable', 'array'],
            'rentrees' => ['nullable', 'array', 'max:3'],
        ], [
            'school_year.regex' => 'L’année s’écrit comme 2026-2027, ou 2026.',
            'declared_on.before_or_equal' => 'La date de déclaration ne peut pas être dans le futur.',
        ], self::noms('admissions'))->validate();

        // Une année remplace celle du même nom en entier : il faut partir de ce que la page dit déjà.
        $annee = trim($donnees['school_year']);
        if (($donnees['target_key'] ?? null) !== $annee && collect($site->admissions ?? [])->contains('school_year', $annee)) {
            throw ValidationException::withMessages(['school_year' => $annee.' figure déjà sur la page. Le lien « Modifier », à côté d’elle, permet de la corriger sans rien perdre.']);
        }

        $pieces = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($donnees['documents_text'] ?? '')) ?: [] as $ligne) {
            $propre = self::textePropre($ligne);
            if ($propre !== null) {
                $pieces[] = $propre;
            }
        }
        if (count($pieces) > 10) {
            throw ValidationException::withMessages(['documents_text' => 'Dix pièces à fournir au plus.']);
        }
        foreach ($pieces as $piece) {
            if (mb_strlen($piece) > 160) {
                throw ValidationException::withMessages(['documents_text' => 'Chaque pièce demandée doit rester sous 160 caractères.']);
            }
        }

        $etapes = [];
        $brutes = is_array($champs['etapes'] ?? null) ? $champs['etapes'] : [];
        foreach (array_keys(self::ETAPES_ADMISSION) as $cle) {
            $ligne = is_array($brutes[$cle] ?? null) ? $brutes[$cle] : [];
            $debut = self::textePropre($ligne['starts_on'] ?? null);
            $fin = self::textePropre($ligne['ends_on'] ?? null);
            if ($debut === null && $fin === null) {
                continue;
            }
            if ($debut === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $debut)) {
                throw ValidationException::withMessages(['etapes.'.$cle.'.starts_on' => 'Il manque une date de début valable pour « '.self::ETAPES_ADMISSION[$cle].' ».']);
            }
            if ($fin !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) || $fin < $debut)) {
                throw ValidationException::withMessages(['etapes.'.$cle.'.ends_on' => 'La date de fin de « '.self::ETAPES_ADMISSION[$cle].' » ne peut pas précéder le début.']);
            }
            $etapes[] = ['step' => $cle, 'starts_on' => $debut, 'ends_on' => $fin, 'label' => null];
        }

        $rentrees = is_array($champs['rentrees'] ?? null) ? array_slice($champs['rentrees'], 0, 3) : [];
        foreach ($rentrees as $rang => $ligne) {
            if (! is_array($ligne)) {
                continue;
            }
            $libelle = self::textePropre($ligne['label'] ?? null);
            $debut = self::textePropre($ligne['starts_on'] ?? null);
            $fin = self::textePropre($ligne['ends_on'] ?? null);
            if ($libelle === null && $debut === null && $fin === null) {
                continue;
            }
            if ($libelle === null || mb_strlen($libelle) > 40) {
                throw ValidationException::withMessages(['rentrees.'.$rang.'.label' => 'Chaque rentrée supplémentaire doit avoir un libellé de 40 caractères au plus.']);
            }
            if ($debut === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $debut)) {
                throw ValidationException::withMessages(['rentrees.'.$rang.'.starts_on' => 'Il manque une date de début valable pour la rentrée « '.$libelle.' ».']);
            }
            if ($fin !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) || $fin < $debut)) {
                throw ValidationException::withMessages(['rentrees.'.$rang.'.ends_on' => 'La date de fin de « '.$libelle.' » ne peut pas précéder le début.']);
            }
            $etapes[] = ['step' => 'rentree', 'starts_on' => $debut, 'ends_on' => $fin, 'label' => $libelle];
        }

        $apres = [
            'school_year' => $annee,
            'where_to_apply' => self::textePropre($donnees['where_to_apply'] ?? null),
            'on_site_only' => (bool) ($donnees['on_site_only'] ?? false),
            'declared_on' => $donnees['declared_on'],
            'documents' => $pieces,
            'steps' => $etapes,
        ];

        return [
            'target_key' => $apres['school_year'],
            'payload' => ['apres' => $apres],
            'evidence' => null,
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>,target_key:string}
     */
    private function validerAgrement(Campus $site, array $champs, bool $parEcole): array
    {
        $jour = self::jour();
        // La preuve dit ce que NTanova a vu : l'école cite sa référence, quoi que dise la requête.
        if ($parEcole) {
            $champs['evidence'] = 'dit_ecole';
        }
        $donnees = Validator::make($champs, [
            'target_key' => ['nullable', 'string', 'max:64'],
            'program_id' => ['nullable', 'uuid'],
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_AGREMENT))],
            'custom_kind' => ['nullable', 'string', 'max:80'],
            'reference' => ['required', 'string', 'max:160'],
            'evidence' => ['required', 'in:'.implode(',', array_keys(self::PREUVES_AGREMENT))],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'source_label' => ['required', 'string', 'max:160'],
            'source_url' => ['nullable', 'string', 'max:300'],
        ], [
            'evidence.required' => 'Il manque la preuve : le document a-t-il été vu ?',
            'issued_on.before_or_equal' => 'La date de délivrance ne peut pas être dans le futur.',
        ], self::noms('agrements'))->validate();

        $programId = self::textePropre($donnees['program_id'] ?? null);
        if ($programId !== null && ! $site->programs()->actifs()->whereKey($programId)->exists()) {
            throw ValidationException::withMessages(['program_id' => 'La formation choisie n’existe pas sur ce site.']);
        }

        $customKind = $donnees['kind'] === 'autre' ? self::textePropre($donnees['custom_kind'] ?? null) : null;
        if ($donnees['kind'] === 'autre' && $customKind === null) {
            throw ValidationException::withMessages(['custom_kind' => 'Il manque la précision : de quelle référence s’agit-il ?']);
        }

        $issuedOn = self::textePropre($donnees['issued_on'] ?? null);
        if ($donnees['evidence'] === 'document_vu' && $issuedOn === null) {
            throw ValidationException::withMessages(['issued_on' => 'Il manque la date du document vu.']);
        }

        $url = self::urlHttps($donnees['source_url'] ?? null, 'source_url');

        $apres = [
            'program_id' => $programId,
            'kind' => $donnees['kind'],
            'custom_kind' => $customKind,
            'reference' => trim($donnees['reference']),
            'issued_on' => $issuedOn,
            'source_label' => trim($donnees['source_label']),
            'source_url' => $url,
            'evidence' => $donnees['evidence'],
        ];

        $cible = self::textePropre($donnees['target_key'] ?? null);
        if ($cible !== null && ! collect($site->accreditations ?? [])->contains(fn (array $a): bool => self::cleAgrement($a) === $cible)) {
            $cible = null;
        }

        return [
            'target_key' => $cible ?? self::cleAgrement($apres),
            'payload' => ['apres' => $apres],
            'evidence' => ['mode' => $donnees['evidence']],
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>,target_key:string}
     */
    private function validerActualite(Campus $site, array $champs, bool $parEcole): array
    {
        $jour = self::jour();
        $regles = [
            'target_key' => ['nullable', 'string', 'max:64'],
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_ACTUALITE))],
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:400'],
            'published_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'media_code' => ['nullable', 'string', 'max:80'],
            'media_caption' => ['nullable', 'string', 'max:160'],
        ];
        if ($parEcole) {
            $regles['accord'] = ['accepted'];
        } else {
            $regles['accord_qui'] = ['required', 'in:'.implode(',', array_keys(self::FONCTIONS_ACCORD))];
            $regles['accord_canal'] = ['required', 'in:'.implode(',', array_keys(self::CANAUX_ACCORD))];
            $regles['accord_le'] = ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour];
            $regles['provided_by_school'] = ['required', 'boolean'];
        }

        $donnees = Validator::make($champs, $regles, [
            'published_on.before_or_equal' => 'La date de publication ne peut pas être dans le futur.',
            'provided_by_school.required' => 'Il manque la signature de cette actualité : l’école ou NTanova.',
            'accord.accepted' => 'Il manque l’accord de l’établissement pour publier cette actualité.',
            'accord_le.required' => 'Il manque la date d’accord de l’établissement : rien ne paraît sans elle.',
            'accord_le.before_or_equal' => 'La date d’accord ne peut pas être dans le futur.',
        ], self::noms('actualites'))->validate();

        $mediaCode = self::textePropre($donnees['media_code'] ?? null);
        if ($mediaCode !== null && ! $site->media()->actifs()->where('public_code', $mediaCode)->exists()) {
            throw ValidationException::withMessages(['media_code' => 'La photo choisie n’est pas active sur ce site.']);
        }

        $apres = [
            'kind' => $donnees['kind'],
            'title' => trim($donnees['title']),
            'body' => trim($donnees['body']),
            'published_on' => $donnees['published_on'],
            'provided_by_school' => $parEcole || (bool) $donnees['provided_by_school'],
            'media_code' => $mediaCode,
            'media_caption' => $mediaCode !== null ? self::textePropre($donnees['media_caption'] ?? null) : null,
        ];

        $evidence = $parEcole
            ? ['canal' => 'espace_ecole', 'date' => $jour]
            : ['qui' => $donnees['accord_qui'], 'canal' => $donnees['accord_canal'], 'date' => $donnees['accord_le']];

        $cible = self::textePropre($donnees['target_key'] ?? null);
        if ($cible !== null && ! collect($site->posts ?? [])->contains(fn (array $p): bool => self::cleActualite($p) === $cible)) {
            $cible = null;
        }

        return [
            'target_key' => $cible ?? self::cleActualite($apres),
            'payload' => ['apres' => $apres],
            'evidence' => $evidence,
        ];
    }

    public function appliquer(CampusSectionProposal $item, Campus $site, User $acteur): void
    {
        match ($item->section) {
            'identite' => $this->appliquerIdentite($item, $site),
            'localisation' => $this->appliquerLocalisation($item, $site),
            'enseignement' => $this->appliquerEnseignement($item, $site),
            'equipements' => $this->appliquerEquipements($item, $site),
            'places_effectifs' => $this->appliquerPlacesEffectifs($item, $site),
            'mot_direction' => $this->appliquerMotDirection($item, $site),
            'photos' => $this->appliquerPhoto($item, $site),
            'telephone' => $this->appliquerRetraitTelephone($item, $site, $acteur),
            'admissions' => $this->appliquerAdmission($item, $site),
            'agrements' => $this->appliquerAgrement($item, $site),
            'actualites' => $this->appliquerActualite($item, $site),
            default => abort(409),
        };
    }

    public function nettoyerFichiersTemporaires(CampusSectionProposal $item): void
    {
        if ($item->section !== 'photos' || $item->operation !== 'enregistrer') {
            return;
        }
        $disque = Storage::disk('local');
        foreach (['fichier', 'fichier_masque'] as $version) {
            foreach (['storage_path', 'thumb_path'] as $cle) {
                $chemin = $item->payload[$version][$cle] ?? null;
                if (is_string($chemin) && str_starts_with($chemin, 'media/propositions/') && $disque->exists($chemin)) {
                    $disque->delete($chemin);
                }
            }
        }
    }

    public static function resume(CampusSectionProposal $item): string
    {
        $rubrique = $item->operation === 'retirer' ? null : ([
            'identite' => 'Identité', 'localisation' => 'Localisation', 'enseignement' => 'Enseignement',
            'equipements' => 'Équipements', 'mot_direction' => 'Mot de la direction',
        ][$item->section] ?? null);

        $detail = self::detail($item);
        if ($detail === self::RIEN_ANNONCE) {
            $rubrique = 'Places et effectifs';
        }

        return ($rubrique === null ? '' : $rubrique.' : ').$detail;
    }

    /** Le même résumé sans le nom de la rubrique, pour les écrans qui viennent de le dire. Entier : le mot de la direction n'est pas coupé. */
    public static function detail(CampusSectionProposal $item, bool $entier = false): string
    {
        $apres = $item->payload['apres'] ?? null;
        $prefixe = $item->urgent ? 'Urgent · ' : '';

        return $prefixe.match ($item->section) {
            'identite' => ($apres['name'] ?? '').(! empty($apres['label']) ? ' — '.$apres['label'] : ''),
            'localisation' => implode(' · ', array_filter([$apres['city'] ?? null, $apres['district'] ?? null, $apres['neighbourhood'] ?? null, $apres['landmark'] ?? null])),
            'enseignement' => implode(', ', array_map(fn (string $c): string => Enseignement::CYCLES[$c] ?? $c, $apres['cycles'] ?? [])),
            'equipements' => self::resumeEquipements($apres['facts'] ?? [], $apres['retires'] ?? []),
            'places_effectifs' => self::resumePlaces($apres['openings'] ?? [], $apres['class_sizes'] ?? []),
            'mot_direction' => $item->operation === 'retirer' ? 'Retirer le mot de la direction' : Str::limit((string) ($apres['statement_body'] ?? ''), $entier ? PHP_INT_MAX : 60),
            'telephone' => 'Retirer le numéro '.(TelephoneCongo::lisible($item->payload['numero'] ?? $item->target_key) ?? 'public'),
            'photos' => $item->operation === 'retirer'
                ? 'Retirer · '.(self::GENRES_MEDIA[$item->payload['kind'] ?? ''] ?? ($item->payload['kind'] === 'signboard' ? 'Enseigne' : 'Photo'))
                    .(! empty($item->payload['caption']) ? ' — '.$item->payload['caption'] : '')
                : (self::GENRES_MEDIA[$apres['kind'] ?? ''] ?? 'Photo').(! empty($apres['caption']) ? ' — '.$apres['caption'] : ''),
            'admissions' => ($item->operation === 'retirer' ? 'Retirer l’admission ' : 'Admission ').($item->target_key ?? ($apres['school_year'] ?? '')),
            'agrements' => (function () use ($item, $apres): string {
                $source = $item->operation === 'retirer' ? ($item->payload['avant'] ?? []) : ($apres ?? []);
                $type = ($source['custom_kind'] ?? null) ?: (self::GENRES_AGREMENT[$source['kind'] ?? ''] ?? 'Référence');

                return ($item->operation === 'retirer' ? 'Retirer · ' : '').$type.' · '.($source['reference'] ?? '');
            })(),
            'actualites' => (function () use ($item, $apres): string {
                $source = $item->operation === 'retirer' ? ($item->payload['avant'] ?? []) : ($apres ?? []);

                return ($item->operation === 'retirer' ? 'Retirer · ' : '').($source['title'] ?? 'Actualité');
            })(),
            default => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
        };
    }

    /**
     * @param  list<array<string,mixed>>  $faits
     * @param  list<array<string,mixed>>  $retires
     */
    private static function resumeEquipements(array $faits, array $retires): string
    {
        $noms = [...array_map(function (array $fait): string {
            $etat = ElementRubrique::etatEquipement($fait);

            return (($fait['label'] ?? null) ?: (self::EQUIPEMENTS[$fait['key'] ?? ''] ?? 'Équipement'))
                .($etat === self::ETATS_EQUIPEMENT['present'] ? '' : ' ('.Str::lcfirst($etat).')');
        }, $faits), ...array_map(fn (array $fait): string => $fait['label'].' (ne plus afficher)', $retires)];
        $reste = count($noms) - 3;

        return implode(', ', array_slice($noms, 0, 3)).match (true) {
            $reste > 1 => ' et '.$reste.' autres',
            $reste === 1 => ' et 1 autre',
            default => '',
        };
    }

    /**
     * @param  list<array<string,mixed>>  $places
     * @param  list<array<string,mixed>>  $effectifs
     */
    private static function resumePlaces(array $places, array $effectifs): string
    {
        $cycles = fn (array $lignes): string => implode(', ', array_unique(array_map(
            fn (array $ligne): string => Enseignement::CYCLES[$ligne['cycle'] ?? ''] ?? 'Niveau à préciser', $lignes)));

        return implode(' · ', array_filter([
            $places === [] ? null : 'Places : '.$cycles($places),
            $effectifs === [] ? null : 'Effectifs : '.$cycles($effectifs),
        ])) ?: self::RIEN_ANNONCE;
    }

    private function appliquerIdentite(CampusSectionProposal $item, Campus $site): void
    {
        $apres = $item->payload['apres'];
        $site->label = $apres['label'] ?? null;
        if ($item->payload['touche_commun'] ?? false) {
            $ecole = $site->institution()->lockForUpdate()->firstOrFail();
            $ecole->name = $apres['name'];
            $ecole->acronym = $apres['acronym'];
            $ecole->kind = $apres['kind'];
            $ecole->founded_year = $apres['founded_year'];
            $ecole->website_url = $apres['website_url'];
            $ecole->facebook_url = $apres['facebook_url'];
            $ecole->facebook_public = (bool) $apres['facebook_public'];
            $ecole->save();
        }
    }

    private function appliquerLocalisation(CampusSectionProposal $item, Campus $site): void
    {
        $apres = $item->payload['apres'];
        $site->city = $apres['city'];
        $site->district = $apres['district'];
        $site->neighbourhood = $apres['neighbourhood'];
        $site->landmark = $apres['landmark'];
        $coordsChangees = $site->latitude != $apres['latitude'] || $site->longitude != $apres['longitude'];
        $site->latitude = $apres['latitude'];
        $site->longitude = $apres['longitude'];
        if ($coordsChangees) {
            $sourceDemandee = $apres['position_source'] ?? null;
            $site->position_source = $apres['latitude'] !== null
                ? ($item->parEcole() ? 'ecole' : (in_array($sourceDemandee, array_keys(self::SOURCES_POSITION), true) ? $sourceDemandee : 'carte_en_ligne'))
                : null;
            $site->located_at = $apres['latitude'] !== null ? ($apres['located_at'] ?? now()) : null;
        } elseif ($apres['latitude'] !== null && isset($apres['position_source']) && ! $item->parEcole()
            && in_array($apres['position_source'], array_keys(self::SOURCES_POSITION), true)) {
            $site->position_source = $apres['position_source'];
        }
        if (isset($apres['surveyed_at'])) {
            $site->surveyed_at = $apres['surveyed_at'];
        }
    }

    /** NTanova écrit les horaires avec les cycles et les langues, l'école non, sauf dans ses anciennes demandes.
     * @param  array<string,mixed>  $contenu
     */
    public static function porteHoraires(array $contenu): bool
    {
        return array_key_exists('shifts', $contenu['apres'] ?? []);
    }

    /** Un relais n'a relevé que les niveaux : les langues, la précision et leurs dates restent celles de la fiche.
     * @param  array<string,mixed>  $contenu
     */
    public static function cyclesSeuls(array $contenu): bool
    {
        return isset($contenu['apres']['cycles']) && ! array_key_exists('teaching_languages', $contenu['apres']);
    }

    private function appliquerEnseignement(CampusSectionProposal $item, Campus $site): void
    {
        $apres = $item->payload['apres'];
        $voulus = $apres['cycles'];
        $actuels = CampusCycle::query()->where('campus_id', $site->id)->lockForUpdate()->get()->keyBy('cycle');

        foreach ($actuels as $cycle => $ligne) {
            if (! in_array($cycle, $voulus, true) && $ligne->retired_at === null) {
                if ($site->programs()->actifs()->where('cycle', $cycle)->exists() || $site->fees()->actifs()->where('cycle', $cycle)->exists()) {
                    throw ValidationException::withMessages(['cycles' => 'Un cycle retiré porte encore des formations ou tarifs actifs.']);
                }
                $ligne->retired_at = now();
                $ligne->save();
            }
        }
        foreach ($voulus as $cycle) {
            $ligne = $actuels->get($cycle);
            if ($ligne) {
                if ($ligne->retired_at !== null) {
                    $ligne->retired_at = null;
                    $ligne->save();
                }
            } else {
                $nouveau = new CampusCycle;
                $nouveau->campus_id = $site->id;
                $nouveau->cycle = $cycle;
                $nouveau->save();
            }
        }

        if (self::cyclesSeuls($item->payload)) {
            return;
        }
        $source = $item->parEcole() ? 'ecole' : 'administration';
        $site->teaching_languages = $apres['teaching_languages'];
        $site->languages_source = $apres['teaching_languages'] !== [] ? $source : null;
        $site->languages_declared_on = $apres['teaching_languages'] !== [] ? $apres['declared_on'] : null;
        $site->curriculum_note = $apres['curriculum_note'];
        if (! self::porteHoraires($item->payload)) {
            return;
        }
        if (PageProposal::ranger($site->shifts) !== PageProposal::ranger($apres['shifts'])) {
            PageProposal::remplacerEnLigne($site);
        }
        $site->shifts = $apres['shifts'];
        $site->shifts_source = $apres['shifts'] !== [] ? $source : null;
        $site->shifts_declared_on = $apres['shifts'] !== [] ? $apres['declared_on'] : null;
    }

    private function appliquerEquipements(CampusSectionProposal $item, Campus $site): void
    {
        $site->facts = self::equipementsApres($site->facts ?? [], $item);
    }

    /**
     * Qui a donné ce renseignement : un relais qui l'a vu, l'école qui l'a écrit, sinon NTanova, même si l'école a confirmé.
     *
     * @param  array<string,mixed>  $ligne
     * @return array<string,mixed>
     */
    public static function avecOrigine(CampusSectionProposal $item, array $ligne): array
    {
        return ['source' => ($ligne['source'] ?? null) === 'terrain' ? 'terrain' : ($item->parEcole() ? 'ecole' : 'administration')] + $ligne;
    }

    /**
     * Les places ou les effectifs demandés : une ligne déjà en ligne garde l'origine qu'elle a, même inconnue.
     *
     * @param  list<array<string,mixed>>  $demandees
     * @param  list<array<string,mixed>>  $enLigne
     * @return list<array<string,mixed>>
     */
    public static function annoncesApres(CampusSectionProposal $item, array $demandees, array $enLigne): array
    {
        return array_map(fn (array $ligne): array => array_any($enLigne, fn (array $actuelle): bool => ConflitElement::memes($actuelle, $ligne))
            ? $ligne : self::avecOrigine($item, $ligne), $demandees);
    }

    /**
     * Les équipements de la page une fois la demande publiée : ceux qu'elle ne nomme pas restent, à leur place.
     *
     * @param  list<array<string,mixed>>  $actuels
     * @return list<array<string,mixed>>
     */
    public static function equipementsApres(array $actuels, CampusSectionProposal $item): array
    {
        $nouveaux = [];
        foreach ($item->payload['apres']['facts'] ?? [] as $fait) {
            $nouveaux[self::cleEquipement($fait)] = self::avecOrigine($item, $fait);
        }
        $vises = self::equipementsVises($item->payload);
        $apres = [];
        foreach ($actuels as $fait) {
            $cle = self::cleEquipement($fait);
            if (! in_array($cle, $vises, true)) {
                $apres[] = $fait;
            } elseif (isset($nouveaux[$cle])) {
                $apres[] = $nouveaux[$cle];
                unset($nouveaux[$cle]);
            }
        }

        return [...$apres, ...array_values($nouveaux)];
    }

    /** @param array<string,mixed> $contenu
     * @return list<string>
     */
    public static function equipementsVises(array $contenu): array
    {
        return array_map(self::cleEquipement(...), [...($contenu['apres']['facts'] ?? []), ...($contenu['apres']['retires'] ?? [])]);
    }

    private function appliquerPlacesEffectifs(CampusSectionProposal $item, Campus $site): void
    {
        $apres = $item->payload['apres'];
        $site->show_openings_public = (bool) $apres['show_openings_public'];
        $site->show_class_sizes_public = (bool) $apres['show_class_sizes_public'];
        $site->openings = self::annoncesApres($item, $apres['openings'], $site->openings ?? []);
        $site->class_sizes = self::annoncesApres($item, $apres['class_sizes'], $site->class_sizes ?? []);
    }

    private function appliquerMotDirection(CampusSectionProposal $item, Campus $site): void
    {
        if ($item->operation === 'retirer') {
            $site->statement_body = null;
            $site->statement_stated_on = null;
            Campus::query()->active()
                ->where('institution_id', $site->institution_id)
                ->whereKeyNot($site->id)
                ->update(['statement_body' => null, 'statement_stated_on' => null]);

            return;
        }
        $apres = $item->payload['apres'];
        $site->statement_body = $apres['statement_body'];
        $site->statement_stated_on = $apres['statement_stated_on'];
        Campus::query()->active()
            ->where('institution_id', $site->institution_id)
            ->whereKeyNot($site->id)
            ->update([
                'statement_body' => $apres['statement_body'],
                'statement_stated_on' => $apres['statement_stated_on'],
            ]);
    }

    private function appliquerRetraitTelephone(CampusSectionProposal $item, Campus $site, User $acteur): void
    {
        $cibleNorm = TelephoneCongo::normaliser($item->target_key ?? ($item->payload['numero'] ?? null));

        // D3 : un retrait urgent confirmé retire aussi le numéro d'enseigne lorsqu'il porte la même valeur normalisée,
        // afin qu'il ne réapparaisse jamais en repli une fois le dossier clos.
        if ($cibleNorm !== null) {
            $site->masquerNumero($cibleNorm);
        } else {
            $site->public_phone = null;
            $site->public_phone_agreed_on = null;
        }

        foreach (PublicationAgreement::query()->where('campus_id', $site->id)
            ->where('section', RubriquePublique::Telephone)->whereNull('closed_at')->lockForUpdate()->get() as $accord) {
            // Un accord redonné depuis la demande, et pas encore en ligne, est le dernier mot de l'école.
            if ($accord->created_at->gt($item->created_at) && in_array($accord->status, PublicationAgreement::EN_ATTENTE, true)) {
                continue;
            }
            if ($cibleNorm === null || TelephoneCongo::memesNumeros($accord->payload['numero'] ?? null, $cibleNorm)) {
                $accord->clore($acteur, 'retire', 'Retrait urgent appliqué.');
            }
        }
    }

    private function appliquerPhoto(CampusSectionProposal $item, Campus $site): void
    {
        if ($item->operation === 'retirer') {
            $media = CampusMedia::query()->actifs()
                ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
                ->lockForUpdate()->find($item->target_key);
            abort_unless($media !== null, 409);
            $media->retired_at = now();
            $media->save();

            return;
        }

        $apres = $item->payload['apres'];
        // Avec des zones cachées, seule la copie masquée se publie ; la photo déposée reste en privé.
        $fichier = $item->payload['fichier_masque'] ?? $item->payload['fichier'];
        $disque = Storage::disk('local');
        $srcImage = $fichier['storage_path'] ?? '';
        $srcThumb = $fichier['thumb_path'] ?? '';
        abort_unless(
            is_string($srcImage) && is_string($srcThumb)
            && str_starts_with($srcImage, 'media/propositions/') && str_starts_with($srcThumb, 'media/propositions/')
            && $disque->exists($srcImage) && $disque->exists($srcThumb)
            && hash_equals($fichier['sha256'], hash_file('sha256', $disque->path($srcImage)))
            && hash_equals($fichier['thumb_sha256'], hash_file('sha256', $disque->path($srcThumb))),
            409,
        );

        $kind = $apres['kind'];
        if ($kind === 'logo') {
            CampusMedia::query()->actifs()->where('institution_id', $site->institution_id)
                ->where('kind', 'logo')->update(['retired_at' => now()]);
        } elseif ($kind === 'cover') {
            CampusMedia::query()->actifs()->where('campus_id', $site->id)
                ->where('kind', 'cover')->update(['retired_at' => now()]);
        } elseif ($kind === 'gallery') {
            if ($site->media()->actifs()->where('kind', 'gallery')->count() >= self::GALERIE_MAX) {
                throw ValidationException::withMessages(['kind' => 'La galerie comporte déjà douze photos actives.']);
            }
        }

        $id = Str::uuid()->toString();
        $destImage = 'media/public/'.$id.'.webp';
        $destThumb = 'media/public/'.$id.'-apercu.webp';
        // Copiés ici, effacés après : une publication reprise ou annulée retrouve toujours ses fichiers.
        $disque->copy($srcImage, $destImage);
        $disque->copy($srcThumb, $destThumb);
        $petitDOrigine = isset($item->payload['fichier_masque']) ? ($item->payload['fichier']['thumb_path'] ?? null) : null;
        DB::afterCommit(fn () => $disque->delete(array_filter([$srcImage, $srcThumb, $petitDOrigine])));

        $media = new CampusMedia;
        $media->id = $id;
        $media->campus_id = $kind === 'logo' ? null : $site->id;
        $media->institution_id = $kind === 'logo' ? $site->institution_id : null;
        $media->kind = $kind;
        $media->subject = $apres['subject'];
        $media->source = $item->parEcole() ? 'ecole' : (isset($apres['pris_le']) ? 'terrain' : 'assistee');
        $media->taken_at = isset($apres['pris_le']) ? Carbon::parse($apres['pris_le']) : null;
        $media->storage_path = $destImage;
        $media->thumb_path = $destThumb;
        $media->sha256 = $fichier['sha256'];
        $media->thumb_sha256 = $fichier['thumb_sha256'];
        $media->width = (int) $apres['width'];
        $media->height = (int) $apres['height'];
        $media->caption = $apres['caption'];
        $media->alt_text = $apres['alt_text'];
        $media->sort_order = $kind === 'gallery' ? $this->rangDeGalerie($item, $site) : 0;
        $media->save();
        $item->payload = ['media_id' => $id] + $item->payload;
    }

    /** L'ordre des envois fait l'ordre de la galerie, même si une photo envoyée plus tard a paru avant celle-ci. */
    private function rangDeGalerie(CampusSectionProposal $item, Campus $site): int
    {
        $galerie = $site->media()->actifs()->where('kind', 'gallery');
        $posterieures = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'photos')->where('operation', 'enregistrer')
            ->where('id', '>', $item->id)->get()->map(fn (CampusSectionProposal $autre): ?string => $autre->payload['media_id'] ?? null)->filter();
        $rang = (clone $galerie)->whereKey($posterieures->values()->all())->min('sort_order');
        if ($rang === null) {
            return (int) $galerie->max('sort_order') + 1;
        }
        $galerie->where('sort_order', '>=', $rang)->increment('sort_order');

        return (int) $rang;
    }

    private function appliquerAdmission(CampusSectionProposal $item, Campus $site): void
    {
        $existantes = collect($site->admissions ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existantes->contains(fn (array $a): bool => ($a['school_year'] ?? null) === $item->target_key), 409);
            $site->admissions = $existantes->reject(fn (array $a): bool => ($a['school_year'] ?? null) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        $site->admissions = $existantes
            ->reject(fn (array $a): bool => ($a['school_year'] ?? null) === $apres['school_year'])
            ->push(self::avecOrigine($item, $apres))
            ->sortByDesc(fn (array $a): string => (string) ($a['school_year'] ?? ''))
            ->values()
            ->all();
    }

    private function appliquerAgrement(CampusSectionProposal $item, Campus $site): void
    {
        $existants = collect($site->accreditations ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existants->contains(fn (array $a): bool => self::cleAgrement($a) === $item->target_key), 409);
            $site->accreditations = $existants->reject(fn (array $a): bool => self::cleAgrement($a) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        if (! empty($apres['program_id']) && ! $site->programs()->actifs()->whereKey($apres['program_id'])->exists()) {
            throw ValidationException::withMessages(['program_id' => 'La formation liée à cette référence n’est plus affichée sur ce site.']);
        }
        $nouvelleCle = self::cleAgrement($apres);
        $site->accreditations = $existants
            ->reject(fn (array $a): bool => in_array(self::cleAgrement($a), [$item->target_key, $nouvelleCle], true))
            ->push($apres)
            ->sortByDesc(fn (array $a): string => (string) ($a['issued_on'] ?? ''))
            ->values()
            ->all();
    }

    private function appliquerActualite(CampusSectionProposal $item, Campus $site): void
    {
        $existantes = collect($site->posts ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existantes->contains(fn (array $p): bool => self::cleActualite($p) === $item->target_key), 409);
            $site->posts = $existantes->reject(fn (array $p): bool => self::cleActualite($p) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        if (! empty($apres['media_code']) && ! $site->media()->actifs()->where('public_code', $apres['media_code'])->exists()) {
            $apres['media_code'] = null;
            $apres['media_caption'] = null;
        }
        $nouvelleCle = self::cleActualite($apres);
        $site->posts = $existantes
            ->reject(fn (array $p): bool => in_array(self::cleActualite($p), [$item->target_key, $nouvelleCle], true))
            ->push($apres)
            ->sortByDesc(fn (array $p): string => (string) ($p['published_on'] ?? ''))
            ->values()
            ->all();
    }

    private static function urlWeb(mixed $valeur, string $champ): ?string
    {
        $propre = self::textePropre($valeur);
        if ($propre === null) {
            return null;
        }
        if (! filter_var($propre, FILTER_VALIDATE_URL) || ! Str::startsWith($propre, ['https://', 'http://'])
            || parse_url($propre, PHP_URL_USER) !== null || parse_url($propre, PHP_URL_PASS) !== null) {
            throw ValidationException::withMessages([$champ => 'Cette adresse web n’est pas valable : elle commence par https://.']);
        }

        return $propre;
    }

    private static function urlHttps(mixed $valeur, string $champ): ?string
    {
        $propre = self::textePropre($valeur);
        if ($propre === null) {
            return null;
        }
        $valide = LireVitrine::lien($propre);
        if ($valide === null) {
            throw ValidationException::withMessages([$champ => 'L’adresse doit commencer par https:// et rester valide.']);
        }

        return $valide;
    }

    /** Un texte renvoyé sans y toucher reste celui de la page, à l'espace et au retour à la ligne près. */
    private static function texteOuActuel(mixed $saisi, ?string $actuel): ?string
    {
        $propre = self::textePropre($saisi);

        return $propre === self::textePropre($actuel) ? $actuel : $propre;
    }

    private static function textePropre(mixed $valeur): ?string
    {
        if (! is_string($valeur)) {
            return null;
        }
        $propre = trim(preg_replace('/\s+/u', ' ', $valeur) ?? '');

        return $propre === '' ? null : $propre;
    }
}
