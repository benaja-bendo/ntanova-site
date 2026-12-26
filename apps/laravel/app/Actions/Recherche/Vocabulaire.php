<?php

namespace App\Actions\Recherche;

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\GeoDivision;
use App\Support\Enseignement;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Les mots que l'annuaire publie aujourd'hui, pour rapprocher un mot mal écrit. Rien d'un brouillon, d'une fiche retirée
 * ou d'une donnée privée n'y entre, et aucun mot tapé par une personne n'y est gardé.
 */
final readonly class Vocabulaire
{
    private const CLE = 'recherche.vocabulaire';

    /** Au-delà, ce n'est plus un mot : on ne cherche pas à le rapprocher. */
    private const LONGUEUR = 30;

    /**
     * @param  string  $textes  tout ce que la recherche sait déjà trouver
     * @param  string  $lieux  la même chose pour le champ « Ville ou quartier »
     * @param  array<string,array{string,string}>  $mots  mot normalisé et mot à afficher, par écriture simplifiée
     * @param  array<string,array{string,string}>  $motsLieux
     */
    private function __construct(private string $textes, private string $lieux, private array $mots, private array $motsLieux) {}

    /** L'empreinte se calcule sur le contenu publié : une reprise ou un retrait, même hors des modèles, renouvelle les mots. */
    public static function lire(): self
    {
        $sources = self::sources();
        $empreintes = DB::query();
        foreach ($sources as $nom => $source) {
            $empreintes->selectSub(DB::query()->fromSub($source, 'ligne')->selectRaw("md5(string_agg(ligne::text, '|' order by ligne::text))"), $nom);
        }
        // Une nouvelle façon de simplifier les mots renouvelle aussi ce qui est gardé.
        $empreinte = filemtime(__FILE__).'.'.implode('.', (array) $empreintes->first());
        $garde = Cache::get(self::CLE);
        if (! is_array($garde) || ($garde['empreinte'] ?? null) !== $empreinte) {
            $garde = ['empreinte' => $empreinte, 'contenu' => self::construire($sources)];
            Cache::put(self::CLE, $garde, now()->addDay());
        }

        return new self(...$garde['contenu']);
    }

    /** Pour compter seulement : les mots déjà gardés, vieux d'un jour au plus, sans relire tout l'annuaire à chaque recherche. */
    public static function gardes(): self
    {
        $garde = Cache::get(self::CLE);

        return is_array($garde) ? new self(...$garde['contenu']) : self::lire();
    }

    /**
     * Les mots publiés les plus proches. « evidente » : une seule possibilité, à une faute près.
     *
     * @return array{mots:list<string>, evidente:bool}
     */
    public function rapprocher(string $mot, bool $lieu = false): array
    {
        $aucun = ['mots' => [], 'evidente' => false];
        $simple = self::simplifier($mot);
        $publies = $lieu ? $this->lieux : $this->textes;
        foreach ($lieu ? TexteRecherche::VILLES : TexteRecherche::VILLES + TexteRecherche::VOISINS as $ecrit => $voisins) {
            if ($simple === self::simplifier($ecrit)) {
                $voisins = array_values(array_filter($voisins, fn ($voisin) => str_contains($publies, ' '.TexteRecherche::normaliser($voisin))));

                return ['mots' => $voisins, 'evidente' => count($voisins) === 1];
            }
        }
        if (strlen($mot) <= 3 || strlen($mot) > self::LONGUEUR || preg_match('/\d/', $mot) || isset(Enseignement::CYCLES[$mot])) {
            return $aucun;
        }
        if ($lieu ? str_contains($this->lieux, ' '.$mot) : str_contains($this->textes, $mot)) {
            return $aucun;
        }
        $parEcart = [];
        foreach ($lieu ? $this->motsLieux : $this->mots as $candidat => [$normal, $affiche]) {
            $ecart = min(self::ecart($simple, $candidat), self::ecart($mot, $normal));
            if ($ecart <= (strlen($mot) >= 7 ? 2 : 1)) {
                $parEcart[$ecart][] = [$candidat, $affiche];
            }
        }
        if (! $parEcart) {
            return $aucun;
        }
        ksort($parEcart);
        $ecart = array_key_first($parEcart);
        $evidente = count($parEcart[$ecart]) === 1
            && ($ecart === 0 || ($ecart === 1 && strlen($mot) >= 5 && $parEcart[$ecart][0][0][0] === $simple[0]));
        $proches = $evidente ? $parEcart[$ecart] : array_slice(array_merge(...$parEcart), 0, 3);

        return ['mots' => array_column($proches, 1), 'evidente' => $evidente];
    }

    /** Le mot de l'annuaire, écrit comme l'annuaire l'écrit ; rien si ce mot n'y est pas. Les métiers et les matières cités par la recherche en font partie. */
    public function connu(string $mot, bool $lieu = false): ?string
    {
        $simple = self::simplifier($mot);
        $publie = $lieu ? $this->motsLieux[$simple] ?? null : $this->mots[$simple] ?? null;
        if ($publie !== null) {
            return $publie[1];
        }
        foreach ($lieu ? TexteRecherche::VILLES : TexteRecherche::VILLES + TexteRecherche::VOISINS as $ecrit => $voisins) {
            foreach ([$ecrit => $voisins[0], ...array_combine($voisins, $voisins)] as $forme => $affiche) {
                if ($simple === self::simplifier(TexteRecherche::normaliser((string) $forme))) {
                    return $affiche;
                }
            }
        }

        return match (true) {
            $lieu => null,
            isset(Enseignement::CYCLES[$mot]) => Str::lower(Enseignement::CYCLES[$mot]),
            isset(TexteRecherche::RYTHMES[$mot]), in_array($mot, TexteRecherche::LANGUES, true), in_array($mot, TexteRecherche::GENERIQUES, true) => $mot,
            default => null,
        };
    }

    /** Ce qui s'entend pareil s'écrit pareil : « informatik » et « informatique », « englais » et « anglais », singulier et pluriel. */
    public static function simplifier(string $mot): string
    {
        $mot = strtr((string) preg_replace('/(?<=...)e?s?$/D', '', $mot), ['ph' => 'f', 'qu' => 'k', 'ck' => 'k', 'ou' => 'u', 'w' => 'u',
            'y' => 'i', 'eau' => 'o', 'au' => 'o', 'ai' => 'e', 'ei' => 'e', 'en' => 'an', 'mpt' => 'nt']);

        return (string) preg_replace(['/c(?![eih])/', '/(.)\1+/'], ['k', '$1'], $mot);
    }

    /** Le nombre de fautes. Deux lettres voisines inversées n'en font qu'une. */
    public static function ecart(string $a, string $b): int
    {
        $ecart = levenshtein($a, $b);
        if ($ecart !== 2 || strlen($a) !== strlen($b)) {
            return $ecart;
        }
        $debut = strspn($a ^ $b, "\0");

        return substr_replace($a, strrev(substr($a, $debut, 2)), $debut, 2) === $b ? 1 : 2;
    }

    /** @return array<string,Builder> */
    private static function sources(): array
    {
        $publiques = Campus::query()->publiques()->select('id');

        return [
            'sites' => Campus::query()->publiques()->join('institutions as ecole', 'campuses.institution_id', '=', 'ecole.id')
                ->select(['ecole.name', 'ecole.acronym', 'campuses.label', 'city', 'district', 'neighbourhood', 'landmark', 'public_number']),
            'niveaux' => CampusCycle::query()->actifs()->whereIn('campus_id', $publiques)->select('cycle')->distinct(),
            'formations' => CampusProgram::query()->actifs()->whereIn('campus_id', $publiques)
                ->select(['title', 'domain_name', 'diploma', 'cycle', 'track', 'schedules'])->distinct(),
            'pays' => GeoDivision::query()->select('name')->distinct(),
        ];
    }

    /**
     * @param  array<string,Builder>  $sources
     * @return array{string,string,array<string,array{string,string}>,array<string,array{string,string}>}
     */
    private static function construire(array $sources): array
    {
        $lignes = array_map(fn (Builder $source) => $source->get(), $sources);
        $mots = $motsLieux = [];
        $textes = TexteRecherche::GENERIQUES;
        $lieux = [];
        foreach ($lignes['sites'] as $site) {
            foreach (array_filter([$site->city, $site->district, $site->neighbourhood]) as $lieu) {
                self::ajouter($motsLieux, $lieu);
                // « tietie » et « pointenoire » : le nom composé écrit d'un seul tenant.
                self::ajouter($motsLieux, $lieu, str_replace(' ', '', TexteRecherche::normaliser($lieu)));
            }
            array_push($lieux, $site->city, $site->district, $site->neighbourhood, $site->landmark);
            array_push($textes, $site->name, $site->acronym, $site->label, $site->public_number);
        }
        $mots = $motsLieux;
        foreach ([...TexteRecherche::GENERIQUES, ...$lignes['niveaux']->pluck('cycle')->diff(['autre_formation'])->map(fn ($cycle) => Enseignement::CYCLES[$cycle] ?? $cycle)] as $mot) {
            self::ajouter($mots, Str::lower($mot));
        }
        foreach ($lignes['formations'] as $formation) {
            self::ajouter($mots, Str::lower($formation->title.' '.$formation->domain_name.' '.($formation->diploma === 'autre' ? '' : $formation->diploma)));
            array_push($textes, $formation->title, $formation->domain_name, $formation->diploma, $formation->cycle, $formation->track);
        }
        $rythmes = $lignes['formations']->pluck('schedules')->flatten()->unique()->all();
        foreach (array_keys(array_intersect(TexteRecherche::RYTHMES, $rythmes)) as $rythme) {
            self::ajouter($mots, $rythme);
        }
        foreach ($lignes['sites'] as $site) {
            self::ajouter($mots, $site->name.' '.$site->label);
        }
        $textes = [...$textes, ...$lignes['niveaux']->pluck('cycle'), ...array_keys(TexteRecherche::RYTHMES)];
        $pays = $lignes['pays']->pluck('name')->all();
        $joindre = fn (array $morceaux): string => ' '.TexteRecherche::normaliser(implode(' ', $morceaux));

        return [$joindre([...$textes, ...$lieux, ...$pays]), $joindre([...$lieux, ...$pays]), $mots, $motsLieux];
    }

    /** Sans forme imposée, chaque mot du texte. À écriture égale, le plus court : « menuiserie » trouve aussi « menuiseries ».
     * @param  array<string,array{string,string}>  $mots
     */
    private static function ajouter(array &$mots, string $texte, ?string $forme = null): void
    {
        foreach ($forme === null ? (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $texte) ?: []) : [$texte] as $mot) {
            $normal = $forme ?? TexteRecherche::normaliser($mot);
            if (strlen($normal) <= 3 || strlen($normal) > self::LONGUEUR || preg_match('/\d/', $normal)) {
                continue;
            }
            $simple = self::simplifier($normal);
            if (! isset($mots[$simple]) || strlen($normal) < strlen($mots[$simple][0])) {
                $mots[$simple] = [$normal, $mot];
            }
        }
    }
}
