<?php

namespace App\Actions\Recherche;

use App\Support\AdressesPubliques;
use App\Support\Enseignement;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Un état d'annuaire partageable. La position du visiteur n'y entre jamais. */
final readonly class Criteres
{
    public const FACETTES = ['niveau' => 'Niveau', 'departement' => 'Département', 'ville' => 'Ville', 'arrondissement' => 'Arrondissement', 'quartier' => 'Quartier', 'type' => 'Statut', 'serie' => 'Série', 'diplome' => 'Diplôme', 'domaine' => 'Domaine', 'rythme' => 'Rythme', 'frais' => 'Frais par mois'];

    public const NIVEAUX = ['M' => 'Crèche et maternelle', 'P' => 'Primaire', 'C' => 'Collège', 'L' => 'Lycée', 'T' => 'Technique et professionnel', 'S' => 'Supérieur et autres formations'];

    public const FRAIS = ['0-15000' => 'Moins de 15 000 FCFA', '15000-30000' => '15 000 à moins de 30 000 FCFA',
        '30000-60000' => '30 000 à moins de 60 000 FCFA', '60000-' => '60 000 FCFA et plus'];

    public TexteRecherche $texte;

    /** @param array<string,string> $valeurs */
    public function __construct(public array $valeurs)
    {
        $this->texte = new TexteRecherche($valeurs['q'] ?? '');
    }

    public static function depuis(Request $request): self
    {
        $validation = Validator::make($request->query(), [
            'q' => 'nullable|string|max:100', 'ou' => 'nullable|string|max:120', 'zone' => 'nullable|string|max:180',
            'page' => 'nullable|integer|between:1,100000', 'tri' => 'nullable|in:nom,recentes,proches',
            'rayon' => 'nullable|in:1000,3000,10000', 'autour' => 'nullable|in:1,3,10',
            'vue' => 'nullable|in:carte,liste', 'ecole' => 'nullable|string|max:180|regex:/^[a-zA-Z0-9_-]+$/D',
            'cadre' => 'nullable|string|max:100', 'exact' => 'nullable|in:1',
        ]);
        abort_if($validation->fails(), 400);
        $valeurs = array_map(fn ($v) => Str::squish((string) $v), array_filter($validation->validated(), filled(...)));
        if (isset($valeurs['cadre'])) {
            $cadre = explode(',', $valeurs['cadre']);
            abort_unless(count($cadre) === 4 && count(array_filter($cadre, 'is_numeric')) === 4, 400);
            [$ouest,$sud,$est,$nord] = array_map('floatval', $cadre);
            abort_unless($ouest >= -180 && $est <= 180 && $sud >= -90 && $nord <= 90 && $ouest <= $est && $sud <= $nord, 400);
        }

        // PHP conserve la dernière valeur d'un paramètre répété. Les liens Astro et les cases HTML en autorisent plusieurs.
        $groupes = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING')) as $paire) {
            [$cle,$brut] = array_pad(explode('=', $paire, 2), 2, '');
            $cle = preg_replace('/\[[0-9]*\]$/D', '', urldecode($cle));
            if (! isset(self::FACETTES[$cle]) && $cle !== 'cycle') {
                continue;
            }
            foreach (explode(',', urldecode($brut)) as $valeur) {
                if (trim($valeur) !== '') {
                    abort_unless(mb_check_encoding($valeur, 'UTF-8') && mb_strlen($valeur) <= 120 && count($groupes[$cle] ?? []) < 24, 400);
                    $groupes[$cle][] = Str::squish($valeur);
                }
            }
        }
        if (isset($valeurs['zone'])) {
            $lieu = explode('/', trim($valeurs['zone'], '/'));
            if ($lieu[0] === 'congo') {
                array_shift($lieu);
            }
            foreach (['ville', 'arrondissement'] as $i => $cle) {
                if (! empty($lieu[$i])) {
                    $groupes[$cle][] = $lieu[$i];
                }
            }
            $valeurs['ou'] ??= $lieu[2] ?? '';
        }
        if (isset($valeurs['autour'])) {
            $valeurs['rayon'] ??= $valeurs['autour'].'000';
        }
        unset($valeurs['autour'], $valeurs['zone']);
        $groupes['niveau'] = array_map(function (string $valeur): string {
            $valeur = str_replace(' ', '_', TexteRecherche::normaliser($valeur));
            foreach (Enseignement::NIVEAUX as $code => $cycles) {
                if (in_array($valeur, $cycles, true)) {
                    return $code;
                }
            }

            return strtoupper($valeur);
        }, [...($groupes['niveau'] ?? []), ...($groupes['cycle'] ?? [])]);
        foreach (self::FACETTES as $cle => $libelle) {
            if (! empty($groupes[$cle])) {
                $valeurs[$cle] = implode(',', array_unique($groupes[$cle]));
            }
        }

        return new self(array_filter($valeurs, filled(...)));
    }

    public function valeur(string $cle): string
    {
        return $this->valeurs[$cle] ?? '';
    }

    /** @return list<string> */
    public function choix(string $cle): array
    {
        return isset($this->valeurs[$cle]) ? explode(',', $this->valeurs[$cle]) : [];
    }

    /** @return list<string> */
    public function cycles(): array
    {
        $cycles = [];
        foreach ($this->choix('niveau') as $niveau) {
            array_push($cycles, ...(Enseignement::NIVEAUX[$niveau] ?? ['inconnu']));
        }
        if ($cycles && $this->texte->cycles) {
            return array_values(array_intersect($cycles, $this->texte->cycles)) ?: ['incompatible'];
        }

        return $cycles ?: $this->texte->cycles;
    }

    /** Les mots de la recherche, sans ses filtres : « anglais · Moungali ». */
    public function intitule(): string
    {
        return implode(' · ', array_filter([$this->valeur('q'), $this->valeur('ou')], filled(...)));
    }

    /** @param array<string,mixed> $changements */
    public function lien(array $changements = []): string
    {
        return AdressesPubliques::annuaire(array_replace(Arr::except($this->valeurs, ['page']), $changements));
    }

    /**
     * D’autres critères ou un autre tri : même vue, mais première page et plus de sélection, qui peut ne plus y être.
     *
     * @param  array<string,mixed>  $changements
     */
    public function affiner(array $changements): string
    {
        return $this->lien(['vue' => $this->carte() ? 'carte' : null, 'ecole' => null, ...$changements]);
    }

    /** La même recherche dans l’autre vue : mêmes critères, même page, même sélection. */
    public function enVue(string $vue, int $page = 1, string $ecole = ''): string
    {
        $ecole = $ecole ?: $this->valeur('ecole');
        $adresse = $this->lien(['vue' => $vue === 'carte' ? 'carte' : ($ecole ? 'liste' : null), 'ecole' => $ecole, 'page' => $page > 1 ? $page : null]);

        if (! preg_match('/([1-9]\d*)$/', $ecole, $numero)) {
            return $adresse;
        }

        // L’école choisie est une ligne de la liste, ou un point : la page s’ouvre à sa hauteur.
        return $adresse.($vue === 'liste' ? '#site-'.$numero[1] : '#carte');
    }

    /** Les critères qu’une page garde d’une adresse à l’autre, sans la sélection. @return array<string,string> */
    public function aPaginer(): array
    {
        return [...Arr::except($this->valeurs, ['page', 'ecole', 'vue']), ...($this->carte() ? ['vue' => 'carte'] : [])];
    }

    public function carte(): bool
    {
        return $this->valeur('vue') === 'carte' || ($this->valeur('ecole') !== '' && $this->valeur('vue') !== 'liste');
    }
}
