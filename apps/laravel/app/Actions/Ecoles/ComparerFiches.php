<?php

namespace App\Actions\Ecoles;

use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ElementRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Support\Enseignement;
use App\Support\MotsDuDossier;
use App\Support\TelephoneCongo;
use Illuminate\Support\Facades\DB;

/**
 * Deux fiches de la même école, renseignement par renseignement. Rien n'est tranché ici.
 *
 * Une valeur connue ne s'efface jamais devant une valeur inconnue : elle passe seule, et cela se lit. « Non » et « retiré » sont des
 * réponses, pas des absences. Une valeur voyage avec sa source et sa date ; quand personne ne les a notées, l'écran le dit.
 *
 * @phpstan-type Cote array{texte: string, source: string, photo: ?string}
 * @phpstan-type Ligne array{cle: string, champ: string, reste: ?Cote, range: ?Cote, etat: 'pareil'|'reste'|'range'|'choix'|'laisse', note: ?string, ecrire: array<string, mixed>}
 */
final class ComparerFiches
{
    public const SANS_SOURCE = 'source non connue';

    /** La valeur n'a pas sa propre source, mais la fiche dit d'où elle vient, en tête de la comparaison. */
    public const PAR_LA_FICHE = 'voir l’origine de la fiche';

    /** En dessous, deux mesures de la même entrée. */
    private const METRES = 25;

    /** La première colonne porte la valeur ; les suivantes l'accompagnent toujours. */
    private const ECOLE = [
        'nom' => ['Nom de l’école', ['name']], 'type' => ['Type d’école', ['kind']], 'sigle' => ['Sigle', ['acronym']], 'annee' => ['Année de création', ['founded_year']],
        'internet' => ['Site internet', ['website_url']], 'facebook' => ['Page Facebook', ['facebook_url', 'facebook_public']],
    ];

    private const LIEU = [
        'libelle' => ['Nom du lieu', ['label']], 'ville' => ['Ville', ['city', 'division_id']], 'arrondissement' => ['Arrondissement', ['district']], 'quartier' => ['Quartier', ['neighbourhood']],
        'repere' => ['Repère', ['landmark']], 'position' => ['Position', ['latitude', 'longitude', 'position_source', 'located_at']], 'visite' => ['Visite sur place', ['surveyed_at']],
        'enseigne' => ['Numéro lu sur l’enseigne', ['signboard_phone']], 'horaires' => ['Horaires', ['shifts', 'shifts_source', 'shifts_declared_on']],
        'langues' => ['Langues', ['teaching_languages', 'languages_source', 'languages_declared_on']], 'presentation' => ['Présentation des cours', ['curriculum_note']],
        'inscriptions' => ['Dates d’inscription', ['admissions']], 'echeances' => ['Dates limites', ['contact_deadlines']], 'agrements' => ['Références administratives', ['accreditations']],
        'actualites' => ['Actualités', ['posts']], 'places' => ['Places disponibles', ['openings', 'show_openings_public']], 'effectifs' => ['Effectifs des classes', ['class_sizes', 'show_class_sizes_public']],
    ];

    /** Ce qui décrit une formation. Une formation se garde entière : jamais la moitié d'une fiche et la moitié de l'autre. */
    private const FORMATION = ['title', 'diploma', 'domain', 'domain_name', 'track', 'schedules', 'sessions', 'duration', 'duration_unit', 'admission_level', 'selection', 'application_fee_xaf', 'diploma_issuer'];

    public function __construct(private readonly NumeroEnseigne $numero) {}

    /**
     * @param  Campus  $range  la fiche qui serait rangée
     * @param  Campus  $reste  celle qui resterait
     * @param  bool  $prive  la personne a le droit de lire un numéro que la page cache
     * @return array{lignes: list<Ligne>, preuve: string}
     */
    public function handle(Campus $range, Campus $reste, bool $prive = false): array
    {
        $a = DB::table('campuses')->find($range->id);
        $b = DB::table('campuses')->find($reste->id);
        $ecoleA = DB::table('institutions')->find($range->institution_id);
        $ecoleB = DB::table('institutions')->find($reste->institution_id);
        $formations = $this->formations($range, $reste);
        $photos = $this->photos($range, $reste);
        $cycles = $this->cycles($range, $reste);
        $lignes = [
            ...$this->colonnes('institutions', self::ECOLE, $ecoleB, $ecoleA, $range, $reste, $prive),
            ...$this->colonnes('campuses', self::LIEU, $b, $a, $range, $reste, $prive),
            ...$this->equipements($range, $reste),
            ...$cycles, ...$formations, ...$photos,
        ];
        $lignes = $this->citerLaFiche($lignes, ['range' => $range, 'reste' => $reste]);

        return ['lignes' => $lignes, 'preuve' => hash('sha256', json_encode([$a, $b, $ecoleA, $ecoleB, array_map(fn (array $une): array => [$une['cle'], $une['etat'], $une['ecrire']], $lignes)], JSON_THROW_ON_ERROR))];
    }

    /**
     * Le nom ou le logo d'une école qui a d'autres lieux ne vient pas forcément de cette fiche : leur source reste inconnue.
     *
     * @param  list<Ligne>  $lignes
     * @param  array{range: Campus, reste: Campus}  $fiches
     * @return list<Ligne>
     */
    private function citerLaFiche(array $lignes, array $fiches): array
    {
        foreach ($fiches as $cote => $fiche) {
            if (! MotsDuDossier::origineNotee($fiche)) {
                continue;
            }
            $partagee = Campus::query()->where('institution_id', $fiche->institution_id)->whereKeyNot($fiche->id)->exists();
            foreach ($lignes as $rang => $une) {
                if (($une[$cote]['source'] ?? null) === self::SANS_SOURCE && ! ($partagee && ($une['cle'] === 'logo' || isset(self::ECOLE[$une['cle']])))) {
                    $lignes[$rang][$cote]['source'] = self::PAR_LA_FICHE;
                }
            }
        }

        return $lignes;
    }

    /**
     * Les formations décrites différemment, où garder l'une ferait perdre ce que seule l'autre dit.
     *
     * @return list<string>
     */
    public function melees(Campus $range, Campus $reste): array
    {
        $melees = array_filter($this->paires($range, $reste), fn (array $paire): bool => $paire[1] !== null && $paire[0]->retired_at === null && $paire[1]->retired_at === null
            && match (count(array_filter([$this->perd($paire[0], $paire[1]), $this->perd($paire[1], $paire[0])]))) {
                2 => true, 1 => $this->contredit($paire[0], $paire[1]), default => false,
            });

        return array_values(array_map(fn (array $paire): string => $paire[0]->title, $melees));
    }

    /**
     * @param  array<string, array{string, list<string>}>  $champs
     * @return list<Ligne>
     */
    private function colonnes(string $table, array $champs, object $b, object $a, Campus $range, Campus $reste, bool $prive): array
    {
        if ($a->id === $b->id) {
            return [];
        }
        // Le nom ou le sigle d'une école vaut pour tous ses lieux : un brouillon rangé ne les change pas.
        $commun = $table === 'institutions' && Campus::query()->where('institution_id', $b->id)->whereKeyNot($reste->id)->exists();
        $lignes = [];
        foreach ($champs as $cle => [$libelle, $colonnes]) {
            [$va, $vb] = [(array) $a, (array) $b];
            [$connuA, $connuB] = [$this->connu($va[$colonnes[0]]), $this->connu($vb[$colonnes[0]])];
            if (! $connuA && ! $connuB) {
                continue;
            }
            $suite = array_slice($colonnes, 1);
            $pareil = $connuA && $connuB && $this->memes($cle, $va, $vb, $colonnes[0]);
            $accompagne = fn (array $v): bool => array_filter($suite, fn (string $colonne): bool => $this->connu($v[$colonne])) !== [];
            $etat = match (true) {
                // La même valeur : celle qui dit d'où elle vient l'emporte.
                $pareil => ! $commun && ! $accompagne($vb) && $accompagne($va) ? 'range' : 'pareil',
                ! $connuA => 'reste',
                $commun => 'laisse',
                $cle === 'enseigne' && ($this->numero->retire($range, $va['signboard_phone']) || $this->numero->retire($reste, $va['signboard_phone'])) => 'laisse',
                $cle === 'visite' && $connuB => $va['surveyed_at'] > $vb['surveyed_at'] ? 'range' : 'reste',
                $connuB => 'choix',
                default => 'range',
            };
            $lignes[] = [
                'cle' => $cle, 'champ' => $libelle, 'etat' => $etat,
                // Le numéro d'une enseigne se lit sur la page, sauf quand un retrait le cache.
                'reste' => $connuB ? $this->cote($cle, $vb, $prive || $this->numero->public($reste) !== null) : null, 'range' => $connuA ? $this->cote($cle, $va, $prive || $this->numero->public($range) !== null) : null,
                'note' => match (true) {
                    $etat === 'laisse' && $commun => 'vaut pour tous les lieux de cette école, qui en a d’autres',
                    $etat === 'laisse' => 'numéro retiré auparavant',
                    $cle === 'visite' && $connuA && $connuB && ! $pareil => 'la plus récente des deux visites',
                    $cle === 'position' && $connuA && $connuB && ! $pareil => 'À '.LireReleve::distance($this->metres($va, $vb)).' l’une de l’autre.',
                    default => null,
                },
                'ecrire' => ['table' => $table, 'valeurs' => array_intersect_key($va, array_flip($colonnes))],
            ];
        }

        return $lignes;
    }

    private function connu(mixed $valeur): bool
    {
        return ! in_array($valeur, [null, '', '[]', '{}', false], true);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function memes(string $cle, array $a, array $b, string $colonne): bool
    {
        return match (true) {
            $cle === 'position' => $this->metres($a, $b) <= self::METRES,
            $cle === 'enseigne' => TelephoneCongo::memesNumeros($a[$colonne], $b[$colonne]),
            is_string($a[$colonne]) && ! str_starts_with($a[$colonne], '[') => TexteRecherche::normaliser($a[$colonne]) === TexteRecherche::normaliser((string) $b[$colonne]),
            default => $a[$colonne] === $b[$colonne],
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function metres(array $a, array $b): float
    {
        $point = fn (array $v): array => ['latitude' => (float) $v['latitude'], 'longitude' => (float) $v['longitude']];

        return LireReleve::metres($point($a), $point($b));
    }

    /**
     * @param  array<string, mixed>  $v
     * @return Cote
     */
    private function cote(string $cle, array $v, bool $prive): array
    {
        $liste = fn (string $colonne): array => json_decode((string) $v[$colonne], true) ?: [];
        $source = fn (?string $qui, ?string $quand): string => implode(', ', array_filter([ElementRubrique::SOURCES[$qui ?? ''] ?? null, $quand === null ? null : 'le '.Enseignement::date($quand)])) ?: self::SANS_SOURCE;

        return ['photo' => null, 'texte' => (string) match ($cle) {
            'nom' => $v['name'], 'type' => Enseignement::TYPES[$v['kind']] ?? 'Autre statut', 'sigle' => $v['acronym'], 'annee' => $v['founded_year'], 'internet' => $v['website_url'],
            'facebook' => $v['facebook_url'].($v['facebook_public'] ? '' : ' (pas affichée)'),
            'libelle' => $v['label'], 'ville' => $v['city'], 'arrondissement' => $v['district'], 'quartier' => $v['neighbourhood'], 'repere' => $v['landmark'],
            'position' => round((float) $v['latitude'], 5).', '.round((float) $v['longitude'], 5), 'visite' => Enseignement::date($v['surveyed_at']),
            'enseigne' => $prive ? (TelephoneCongo::lisible($v['signboard_phone']) ?? $v['signboard_phone']) : 'Un numéro caché sur la page',
            'horaires' => ElementRubrique::texteChamp('shifts', $liste('shifts')), 'langues' => ElementRubrique::texteChamp('teaching_languages', $liste('teaching_languages')),
            'presentation' => $v['curriculum_note'],
            'inscriptions' => implode(' ; ', array_map(fn (array $une): string => implode(' · ', array_filter([$une['school_year'] ?? null, $une['where_to_apply'] ?? null, ...ElementRubrique::textesEtapes($une['steps'] ?? [])])), $liste('admissions'))),
            'echeances' => Enseignement::nombre(count($liste('contact_deadlines')), 'date limite', 'dates limites'),
            'agrements' => implode(', ', array_map(fn (array $un): string => (string) ($un['reference'] ?? 'sans référence'), $liste('accreditations'))),
            'actualites' => implode(', ', array_column($liste('posts'), 'title')),
            'places' => ElementRubrique::texteChamp('openings', $liste('openings')), default => ElementRubrique::texteChamp('class_sizes', $liste('class_sizes')),
        }, 'source' => match ($cle) {
            'position' => implode(', ', array_filter([$v['position_source'] === null ? null : MotsDuDossier::position($v['position_source']), $v['located_at'] === null ? null : 'le '.Enseignement::date($v['located_at'])])) ?: self::SANS_SOURCE,
            'horaires' => $source($v['shifts_source'], $v['shifts_declared_on']), 'langues' => $source($v['languages_source'], $v['languages_declared_on']),
            // Chaque annonce porte déjà sa date et sa source.
            'places', 'effectifs', 'visite' => '', default => self::SANS_SOURCE,
        }];
    }

    /** @return list<Ligne> */
    private function equipements(Campus $range, Campus $reste): array
    {
        [$a, $b] = [ContenuRubrique::equipementsDuSite($range), ContenuRubrique::equipementsDuSite($reste)];
        $connu = fn (?array $fait): bool => $fait !== null && ! in_array(ContenuRubrique::etatConnu($fait), ['', 'non_precise'], true);
        $cote = fn (array $fait): array => ['photo' => null, 'texte' => ElementRubrique::etatEquipement($fait).(filled($fait['note'] ?? null) ? ' ('.$fait['note'].')' : ''),
            'source' => implode(', ', array_filter([ElementRubrique::SOURCES[$fait['source'] ?? ''] ?? null, filled($fait['observed_on'] ?? null) ? 'le '.Enseignement::date($fait['observed_on']) : null])) ?: self::SANS_SOURCE];
        $lignes = [];
        foreach ($a + $b as $cle => $ligne) {
            [$fa, $fb] = [$a[$cle]['actuel'] ?? null, $b[$cle]['actuel'] ?? null];
            if (! $connu($fa) && ! $connu($fb)) {
                continue;
            }
            $lignes[] = ['cle' => 'equipement_'.$cle, 'champ' => $ligne['libelle'], 'reste' => $connu($fb) ? $cote($fb) : null, 'range' => $connu($fa) ? $cote($fa) : null, 'note' => null,
                'etat' => match (true) {
                    ! $connu($fa) => 'reste', ! $connu($fb) => 'range',
                    ContenuRubrique::etatConnu($fa) === ContenuRubrique::etatConnu($fb) => 'pareil', default => 'choix',
                }, 'ecrire' => ['equipement' => $cle, 'fait' => $fa]];
        }

        return $lignes;
    }

    /** Un niveau que la fiche ne cite pas est inconnu ; un niveau retiré est une réponse. @return list<Ligne> */
    private function cycles(Campus $range, Campus $reste): array
    {
        [$a, $b] = array_map(fn (Campus $site): array => $site->cycles()->get()->keyBy('cycle')->all(), [$range, $reste]);
        $cote = fn (object $niveau): array => ['texte' => $niveau->retired_at === null ? 'Présent' : 'Retiré', 'source' => self::SANS_SOURCE, 'photo' => null];
        $lignes = [];
        foreach (Enseignement::CYCLES as $cle => $libelle) {
            [$na, $nb] = [$a[$cle] ?? null, $b[$cle] ?? null];
            if ($na === null && $nb === null) {
                continue;
            }
            $lignes[] = ['cle' => 'niveau_'.$cle, 'champ' => 'Niveau '.$libelle, 'reste' => $nb ? $cote($nb) : null, 'range' => $na ? $cote($na) : null, 'note' => null,
                'etat' => match (true) {
                    $na === null => 'reste', $nb === null => 'range', ($na->retired_at === null) === ($nb->retired_at === null) => 'pareil', default => 'choix',
                }, 'ecrire' => ['cycle' => $cle, 'retire' => $na?->getRawOriginal('retired_at')]];
        }

        return $lignes;
    }

    /** @return list<Ligne> */
    private function formations(Campus $range, Campus $reste): array
    {
        $cote = fn (object $f): array => ['photo' => null, 'texte' => $f->retired_at === null ? $this->decrire($f) : 'Retirée',
            'source' => $f->details_declared_on === null ? self::SANS_SOURCE : 'le '.Enseignement::date($f->details_declared_on)];
        $lignes = [];
        foreach ($this->paires($range, $reste) as [$a, $b]) {
            $etat = match (true) {
                $b === null => $a->retired_at === null ? 'range' : 'laisse',
                ($a->retired_at === null) !== ($b->retired_at === null) => 'choix',
                $a->retired_at !== null => 'pareil',
                $this->contredit($a, $b) => 'choix',
                // Aucune ne contredit l'autre : celle qui en dit davantage se garde.
                $this->perd($b, $a) => 'range',
                $this->perd($a, $b) => 'reste',
                default => 'pareil',
            };
            $lignes[] = ['cle' => 'formation_'.$a->id, 'champ' => 'Formation « '.$a->title.' »', 'reste' => $b ? $cote($b) : null, 'range' => $cote($a), 'etat' => $etat,
                'note' => $etat === 'laisse' ? 'formation retirée' : null, 'ecrire' => ['echange' => ['campus_programs', 'campus_id', $a->id, $b?->id]]];
        }

        return $lignes;
    }

    /** @return list<array{object, ?object}> */
    private function paires(Campus $range, Campus $reste): array
    {
        $cle = fn (object $f): string => $f->cycle.'|'.TexteRecherche::normaliser($f->title);
        // Une formation en cours passe devant une formation retirée au même nom.
        [$a, $b] = array_map(fn (Campus $site): array => DB::table('campus_programs')->where('campus_id', $site->id)->orderByRaw('retired_at is null')->orderBy('id')->get()->keyBy($cle)->all(), [$range, $reste]);

        return array_map(fn (string $nom, object $f): array => [$f, $b[$nom] ?? null], array_keys($a), $a);
    }

    /** Garder $garde ferait perdre un détail que seule $autre donne. */
    private function perd(object $garde, object $autre): bool
    {
        return array_filter(self::FORMATION, fn (string $colonne): bool => ! $this->connu($garde->$colonne) && $this->connu($autre->$colonne)) !== [];
    }

    private function contredit(object $a, object $b): bool
    {
        return array_filter(self::FORMATION, fn (string $colonne): bool => $colonne !== 'title' && $this->connu($a->$colonne) && $this->connu($b->$colonne) && $a->$colonne !== $b->$colonne) !== [];
    }

    private function decrire(object $f): string
    {
        return implode(' · ', array_filter([
            Enseignement::DIPLOMES[$f->diploma ?? ''] ?? null, $f->domain_name, $f->track, $f->duration === null ? null : (float) $f->duration.' '.$f->duration_unit,
            implode(', ', array_map(fn (string $rythme): string => Enseignement::RYTHMES[$rythme] ?? $rythme, json_decode($f->schedules, true) ?: [])),
            Enseignement::nombre(count(json_decode($f->sessions, true) ?: []), 'groupe', 'groupes'), $f->admission_level, $f->selection, $f->diploma_issuer,
        ]));
    }

    /** @return list<Ligne> */
    private function photos(Campus $range, Campus $reste): array
    {
        $lire = fn (Campus $site) => CampusMedia::query()->visibles()->where('campus_id', $site->id)->orderBy('sort_order')->orderBy('id')->get();
        [$a, $b] = [$lire($range), $lire($reste)];
        $lignes = [];
        if ($range->institution_id !== $reste->institution_id) {
            $logo = fn (Campus $site) => CampusMedia::query()->visibles()->where('institution_id', $site->institution_id)->where('kind', 'logo')->first();
            [$la, $lb] = [$logo($range), $logo($reste)];
            $partage = Campus::query()->whereIn('institution_id', [$range->institution_id, $reste->institution_id])->whereKeyNot([$range->id, $reste->id])->exists();
            if ($la !== null) {
                $lignes[] = $this->photo('logo', 'Logo', $la, $lb, $range, $reste, 'institution_id', $partage ? 'le logo vaut pour tous les lieux de son école, qui en a d’autres' : null);
            }
        }
        $retirees = CampusMedia::query()->whereNotNull('retired_at')->where(fn ($q) => $q->whereIn('campus_id', [$range->id, $reste->id])
            ->orWhereIn('institution_id', [$range->institution_id, $reste->institution_id]))->pluck('sha256')->filter()->all();
        $noms = CampusMedia::noms($a);
        foreach ($a as $media) {
            $seule = in_array($media->kind, CampusMedia::EN_TETE, true) ? $b->firstWhere('kind', $media->kind) : null;
            $lignes[] = $this->photo('photo_'.$media->id, $noms[$media->id], $media, $seule, $range, $reste, 'campus_id', match (true) {
                in_array($media->sha256, $retirees, true) => 'cette image a déjà été retirée',
                $seule?->sha256 !== $media->sha256 && $media->sha256 !== null && $b->contains('sha256', $media->sha256) => 'la fiche qui reste a déjà cette image',
                default => null,
            });
        }

        return $lignes;
    }

    /** @return Ligne */
    private function photo(string $cle, string $nom, CampusMedia $a, ?CampusMedia $b, Campus $range, Campus $reste, string $colonne, ?string $laisse): array
    {
        $cote = fn (CampusMedia $media, Campus $site): array => ['texte' => $media->caption ?? $media->alt_text ?? 'Photo sans légende', 'photo' => route('admin.catalogue.photo', [$site, $media]),
            'source' => $media->taken_at === null ? self::SANS_SOURCE : 'prise le '.Enseignement::date($media->taken_at)];

        return ['cle' => $cle, 'champ' => $nom, 'reste' => $b ? $cote($b, $reste) : null, 'range' => $cote($a, $range), 'note' => $laisse,
            'etat' => match (true) {
                $laisse !== null => 'laisse', $b === null => 'range', $b->sha256 !== null && $b->sha256 === $a->sha256 => 'pareil', default => 'choix',
            }, 'ecrire' => ['echange' => ['campus_media', $colonne, $a->id, $b?->id]]];
    }
}
