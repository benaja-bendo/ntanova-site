<?php

namespace App\Actions\Recherche;

use App\Support\Enseignement;
use Illuminate\Support\Str;

/** Vocabulaire volontairement limité. Une heure n'est jamais déduite d'un simple rythme. */
final class TexteRecherche
{
    private const VIDES = ['de', 'du', 'des', 'd', 'la', 'le', 'les', 'l', 'a', 'au', 'aux', 'en', 'et', 'pour', 'un', 'une', 'je', 'cherche', 'veux', 'voudrais', 'dans', 'pres', 'avec'];

    public const GENERIQUES = ['ecoles', 'ecole', 'formation', 'formations', 'cours'];

    /** Seulement si la recherche ne donne rien. Plusieurs voisins : la personne choisit. « info » et les débuts de mots trouvent déjà. */
    public const VOISINS = [
        'maternel' => ['maternelle'], 'creche' => ['maternelle'], 'garderie' => ['crèche', 'maternelle'], 'nursery' => ['crèche', 'maternelle'],
        'secondaire' => ['collège', 'lycée'], 'universite' => ['supérieur'], 'universitaire' => ['supérieur'],
        'baccalaureat' => ['bac'], 'cour' => ['cours'], 'groupescolaire' => ['groupe scolaire'], 'ordinateur' => ['informatique'],
        // Une classe mène à son niveau.
        '6eme' => ['collège'], '5eme' => ['collège'], '4eme' => ['collège'], '3eme' => ['collège'], 'sixieme' => ['collège'],
        'cinquieme' => ['collège'], 'quatrieme' => ['collège'], 'troisieme' => ['collège'], '2nde' => ['lycée'], '1ere' => ['lycée'],
        'seconde' => ['lycée'], 'premiere' => ['lycée'], 'terminale' => ['lycée'], 'tle' => ['lycée'],
        // Un métier mène à sa formation.
        'informaticien' => ['informatique'], 'menuisier' => ['menuiserie'], 'comptable' => ['comptabilité'], 'architecte' => ['architecture'],
        'mecanicien' => ['mécanique'], 'electricien' => ['électricité'], 'coiffeur' => ['coiffure'], 'coiffeuse' => ['coiffure'],
        'couturier' => ['couture'], 'couturiere' => ['couture'], 'cuisinier' => ['cuisine'], 'cuisiniere' => ['cuisine'],
        'macon' => ['maçonnerie'], 'plombier' => ['plomberie'], 'soudeur' => ['soudure'], 'secretaire' => ['secrétariat'],
    ];

    /** Les villes telles qu'on les abrège. */
    public const VILLES = ['braza' => ['Brazzaville'], 'bzv' => ['Brazzaville'], 'pn' => ['Pointe-Noire'], 'pnr' => ['Pointe-Noire'], 'ponton' => ['Pointe-Noire']];

    /** Un seul nom, pas un mot répété : « tie » seul se trouve aussi dans « métiers ». */
    private const NOMS_DOUBLES = '/\b(tie|poto) \1\b/';

    private const LANGUES = ['anglais', 'espagnol', 'francais', 'italien', 'portugais', 'allemand', 'chinois', 'lingala', 'kituba'];

    public const RYTHMES = ['jour' => 'jour', 'journee' => 'jour', 'soir' => 'soir', 'soiree' => 'soir', 'weekend' => 'weekend', 'matin' => 'matin', 'apresmidi' => 'apres_midi'];

    /** @var list<string> */
    public array $mots = [];

    /** @var list<string> */
    public array $cycles = [];

    /** @var list<string> */
    public array $rythmes = [];

    /** @var list<string> */
    public array $termes = [];

    public ?string $debut = null;

    public bool $strict = false;

    public ?string $serie = null;

    public ?string $classe = null;

    public function __construct(string $texte)
    {
        $texte = self::normaliser((string) preg_replace('/\b([01]?\d|2[0-3]):([0-5]\d)\b/', '$1h$2', $texte));
        $texte = str_replace(['week end', 'apres midi'], ['weekend', 'apresmidi'], $texte);
        $texte = preg_replace_callback('/\b(apres|a partir de) ([01]?[0-9]|2[0-3]) *h(?:eures?)?(?: *([0-5][0-9]))?\b/', function (array $heures): string {
            $this->debut = sprintf('%02d:%02d', $heures[2], $heures[3] ?? 0);
            $this->strict = $heures[1] === 'apres';

            return '';
        }, $texte, 1);
        $texte = preg_replace_callback('/\bserie ([a-z][0-9]?)\b/', function (array $serie): string {
            $this->serie = $serie[1];

            return '';
        }, $texte, 1);
        $texte = preg_replace_callback('/\b(?:classe (?:de )?)?(cp|ce|cm) ?([12])\b/', function (array $classe): string {
            $this->classe = $classe[1].$classe[2];
            $this->cycles[] = 'primaire';

            return '';
        }, $texte, 1);
        $texte = preg_replace(self::NOMS_DOUBLES, '$1_$1', $texte);
        $termes = array_values(array_unique(array_diff(explode(' ', $texte), ['', ...self::VIDES])));
        if (count($termes) > 1 || $this->debut || $this->serie || $this->classe) {
            $termes = array_values(array_diff($termes, self::GENERIQUES));
        }
        foreach (str_replace('_', ' ', $termes) as $terme) {
            $this->termes[] = $terme;
            $cycle = rtrim($terme, 's');
            if (isset(Enseignement::CYCLES[$cycle])) {
                $this->cycles[] = $cycle;
            } elseif (isset(self::RYTHMES[$terme])) {
                $this->rythmes[] = self::RYTHMES[$terme];
            } else {
                $this->mots[] = $terme;
            }
        }
    }

    /** @return list<string> */
    public function langues(): array
    {
        return array_values(array_intersect($this->mots, self::LANGUES));
    }

    /** Le numéro d'une école, écrit seul ou comme l'écran le montre : « 700001 », « nº 700001 », « n° 700001 », « no 700001 ». */
    public static function numero(string $texte): ?string
    {
        return preg_match('/^\s*(?:(?:n[º°o]?|numéro|numero)[.\s]*)?(\d+)\s*$/iu', $texte, $lu) ? $lu[1] : null;
    }

    public static function normaliser(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texte, 'fr'))));
    }

    /** Change des mots dans le texte tel qu'il est écrit, sans toucher aux autres. Les signes et les émojis disparaissent.
     * @param  array<string,string>  $mots  nouveau mot, par mot normalisé
     */
    public static function remplacer(string $texte, array $mots): string
    {
        $morceaux = preg_split('/([\p{L}\p{M}\p{N}]+)/u', $texte, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($morceaux as $i => $morceau) {
            $morceaux[$i] = $i % 2 ? ($mots[self::normaliser($morceau)] ?? $morceau) : preg_replace('/[^\s\'’:-]+/u', ' ', $morceau);
        }

        return Str::squish(implode('', $morceaux));
    }

    /** Seules des expressions SQL littérales du dépôt entrent ici. Aucun paramètre de visiteur. */
    public static function sql(string $expression): string
    {
        return "trim(regexp_replace(translate(replace(replace(lower(translate($expression, 'ÀÂÄÁÃÇÉÊÈËÍÎÏÔÖÓÕÙÛÜÚŸÑŒÆ', 'aaaaaceeeeiiioooouuuuynœæ')), 'œ', 'oe'), 'æ', 'ae'), 'àâäáãçéêèëíîïôöóõùûüúÿñ', 'aaaaaceeeeiiioooouuuuyn'), '[^a-z0-9]+', ' ', 'g'))";
    }
}
