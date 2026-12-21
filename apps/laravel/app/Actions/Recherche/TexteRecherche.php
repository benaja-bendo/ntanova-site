<?php

namespace App\Actions\Recherche;

use App\Support\Enseignement;
use Illuminate\Support\Str;

/** Vocabulaire volontairement limité. Une heure n'est jamais déduite d'un simple rythme. */
final class TexteRecherche
{
    private const VIDES = ['de', 'du', 'des', 'd', 'la', 'le', 'les', 'l', 'a', 'au', 'aux', 'en', 'et', 'pour', 'un', 'une'];

    private const RYTHMES = ['jour' => 'jour', 'journee' => 'jour', 'soir' => 'soir', 'soiree' => 'soir', 'weekend' => 'weekend', 'matin' => 'matin', 'apresmidi' => 'apres_midi'];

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
        $termes = array_values(array_unique(array_diff(explode(' ', $texte), ['', ...self::VIDES])));
        if (count($termes) > 1 || $this->debut || $this->serie || $this->classe) {
            $termes = array_values(array_diff($termes, ['ecoles', 'ecole', 'formation', 'formations', 'cours']));
        }
        foreach ($termes as $terme) {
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
        return array_values(array_intersect($this->mots, ['anglais', 'espagnol', 'francais', 'italien', 'portugais', 'allemand', 'chinois', 'lingala', 'kituba']));
    }

    public static function normaliser(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texte, 'fr'))));
    }

    /** Seules des expressions SQL littérales du dépôt entrent ici. Aucun paramètre de visiteur. */
    public static function sql(string $expression): string
    {
        return "trim(regexp_replace(translate(replace(replace(lower(translate($expression, 'ÀÂÄÁÃÇÉÊÈËÍÎÏÔÖÓÕÙÛÜÚŸÑŒÆ', 'aaaaaceeeeiiioooouuuuynœæ')), 'œ', 'oe'), 'æ', 'ae'), 'àâäáãçéêèëíîïôöóõùûüúÿñ', 'aaaaaceeeeiiioooouuuuyn'), '[^a-z0-9]+', ' ', 'g'))";
    }
}
