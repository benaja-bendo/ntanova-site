<?php

namespace App\Actions\Pages;

use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Support\Enseignement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FraisPublics
{
    public const CYCLES = ['creche' => 'Crèche', 'maternelle' => 'Maternelle', 'primaire' => 'Primaire', 'college' => 'Collège', 'lycee' => 'Lycée', 'technique' => 'Technique', 'superieur' => 'Supérieur', 'autre_formation' => 'Autre formation'];

    public const PERIODES = ['mois' => 'mois', 'trimestre' => 'trimestre', 'annee' => 'année', 'autre' => 'autre période'];

    public const CANTINE = ['jour' => 'jour', 'mois' => 'mois', 'trimestre' => 'trimestre', 'annee' => 'année'];

    public const MODES = ['exact' => 'Montant exact', 'minimum' => 'À partir de', 'fourchette' => 'Fourchette'];

    /** La grille complète est l'objet de l'accord, y compris le zéro explicite et les conditions.
     * @param  array<string,mixed>  $champs
     * @return array{tarifs:list<array<string,mixed>>}
     */
    public static function valider(array $champs): array
    {
        $montant = 'integer|min:0|max:50000000';
        $donnees = Validator::make($champs, [
            'tarifs' => 'required|array|list|min:1|max:60',
            'tarifs.*' => 'required|array:cycle,annee,classe,mode,montant,maximum,periode,detail,mois,inscription,reinscription,cantine,periode_cantine,conditions',
            'tarifs.*.cycle' => ['required', Rule::in(array_keys(self::CYCLES))],
            'tarifs.*.annee' => 'required|string|max:30',
            'tarifs.*.classe' => 'nullable|string|max:40',
            'tarifs.*.mode' => ['required', Rule::in(array_keys(self::MODES))],
            'tarifs.*.montant' => 'required|'.$montant,
            'tarifs.*.maximum' => 'nullable|'.$montant,
            'tarifs.*.periode' => ['required', Rule::in(array_keys(self::PERIODES))],
            'tarifs.*.detail' => 'nullable|string|max:80',
            'tarifs.*.mois' => 'nullable|integer|between:1,12',
            'tarifs.*.inscription' => 'nullable|'.$montant, 'tarifs.*.reinscription' => 'nullable|'.$montant,
            'tarifs.*.cantine' => 'nullable|'.$montant,
            'tarifs.*.periode_cantine' => ['nullable', Rule::in(array_keys(self::CANTINE))],
            'tarifs.*.conditions' => 'nullable|string|max:300',
        ])->validate();
        $tarifs = [];
        foreach ($donnees['tarifs'] as $i => $ligne) {
            [$champ, $erreur] = match (true) {
                $ligne['mode'] === 'fourchette' && ! isset($ligne['maximum']) => ['maximum', 'Il manque le maximum de la fourchette.'],
                $ligne['mode'] !== 'fourchette' && isset($ligne['maximum']) => ['maximum', 'Ce champ sert seulement pour une fourchette : il doit rester vide.'],
                isset($ligne['maximum']) && $ligne['maximum'] <= $ligne['montant'] => ['maximum', 'Le maximum doit être plus grand que le minimum.'],
                $ligne['periode'] === 'autre' && blank($ligne['detail'] ?? null) => ['detail', 'Il manque le nom de cette autre période.'],
                $ligne['periode'] !== 'autre' && filled($ligne['detail'] ?? null) => ['detail', 'Ce champ sert seulement pour une autre période : il doit rester vide.'],
                isset($ligne['mois']) && $ligne['periode'] !== 'mois' => ['mois', 'Ce champ sert seulement pour un tarif mensuel : il doit rester vide.'],
                isset($ligne['cantine']) && ! isset($ligne['periode_cantine']) => ['periode_cantine', 'Il manque la période de la cantine.'],
                isset($ligne['periode_cantine']) && ! isset($ligne['cantine']) => ['cantine', 'Il manque le prix de la cantine.'],
                default => [null, null],
            };
            if ($champ !== null) {
                throw ValidationException::withMessages(["tarifs.$i.$champ" => $erreur]);
            }
            foreach ($ligne as $cle => $valeur) {
                if (is_string($valeur)) {
                    $ligne[$cle] = Str::squish($valeur);
                }
            }
            $tarifs[] = $ligne;
        }

        return compact('tarifs');
    }

    /** Un montant ne se coupe jamais en bout de ligne : toutes ses espaces sont insécables. */
    public static function argent(int|string $montant): string
    {
        return number_format((int) $montant, 0, ',', "\u{A0}")."\u{A0}FCFA";
    }

    /** @param array<string,mixed> $ligne */
    public static function texte(array $ligne): string
    {
        $contexte = self::CYCLES[$ligne['cycle']].(filled($ligne['classe'] ?? null) ? ' · '.$ligne['classe'] : '').' · '.$ligne['annee'];

        return implode(' · ', [$contexte, ...self::prix($ligne)]);
    }

    /** « Autre formation · Anglais · 2026-2027 · 15 000 FCFA… » se lit depuis « Anglais » ; sans nom de cours, rien ne s'ôte. */
    public static function lue(string $ligne): string
    {
        return (string) preg_replace('/^'.self::CYCLES['autre_formation'].' · (?=[^·]+ · [^·]+ · (?:À partir de |De )?[\d\x{A0}]+FCFA )/u', '', $ligne);
    }

    /** Le prix et ce qui l'accompagne, sans la classe ni l'année.
     * @param  array<string,mixed>  $ligne
     * @return non-empty-list<string>
     */
    public static function prix(array $ligne): array
    {
        $postes = self::postes($ligne);
        $parts = [$postes['scolarite']];
        if ($postes['mois'] !== null) {
            $parts[] = $postes['mois'];
        }
        foreach ($postes['annexes'] as $titre => $montant) {
            $parts[] = $titre.' '.$montant;
        }
        if ($postes['conditions'] !== null) {
            $parts[] = $postes['conditions'];
        }

        return $parts;
    }

    /** Ce que l'on paie, poste par poste.
     * @param  array<string,mixed>  $ligne
     * @return array{scolarite:string,mois:?string,annexes:array<string,string>,conditions:?string}
     */
    private static function postes(array $ligne): array
    {
        $argent = self::argent(...);
        $montant = match ($ligne['mode']) {
            default => throw new \InvalidArgumentException('Présentation du tarif inconnue.'),
            'exact' => $argent($ligne['montant']),
            'minimum' => 'À partir de '.$argent($ligne['montant']),
            'fourchette' => 'De '.$argent($ligne['montant']).' à '.$argent($ligne['maximum']),
        };
        $periode = $ligne['periode'] === 'autre' ? $ligne['detail'] : 'par '.self::PERIODES[$ligne['periode']];
        $annexes = [];
        foreach (['inscription' => 'Inscription', 'reinscription' => 'Réinscription'] as $champ => $titre) {
            if (isset($ligne[$champ])) {
                $annexes[$titre] = $argent($ligne[$champ]);
            }
        }
        if (isset($ligne['cantine'])) {
            $annexes['Cantine'] = $argent($ligne['cantine']).' par '.self::CANTINE[$ligne['periode_cantine']];
        }

        return [
            'scolarite' => $montant.' '.$periode,
            'mois' => isset($ligne['mois']) ? $ligne['mois'].((int) $ligne['mois'] === 1 ? ' mois facturé' : ' mois facturés') : null,
            'annexes' => $annexes, 'conditions' => filled($ligne['conditions'] ?? null) ? $ligne['conditions'] : null,
        ];
    }

    /**
     * Les tarifs d'un site, par année et par accord : ce que l'on paie d'un côté, chaque montant à sa place.
     * L'année la plus récente se lit d'abord ; une année inconnue reste écrite, à la fin.
     *
     * @param  Collection<int,CampusFee>  $frais
     * @param  Collection<int,CampusProgram>  $formations
     * @param  bool  $choix  la grille d'une formation ou d'une classe déjà nommée au-dessus
     * @return list<array{annee:?string,accord:string,lignes:list<array{intitule:string,scolarite:string,mois:?string,annexes:array<string,string>,conditions:?string}>}>
     */
    public static function grille(Collection $frais, Collection $formations, bool $choix = false): array
    {
        $titres = $formations->pluck('title', 'id');
        $grille = [];
        $ordre = array_flip(array_keys(self::CYCLES));
        foreach ($frais->sortBy(fn (CampusFee $tarif): array => [$ordre[$tarif->cycle], Enseignement::rang($tarif->level_label), (string) $tarif->level_label]) as $tarif) {
            $cle = $tarif->school_year.'|'.$tarif->confirmed_on;
            $grille[$cle] ??= ['annee' => $tarif->school_year, 'accord' => $tarif->confirmed_on, 'lignes' => []];
            $grille[$cle]['lignes'][] = [
                'intitule' => self::intitule($tarif, $titres->get($tarif->program_id ?? ''), $choix),
                ...self::postes($tarif->ligne()),
            ];
        }

        usort($grille, fn (array $a, array $b): int => [$b['annee'] ?? '', $b['accord']] <=> [$a['annee'] ?? '', $a['accord']]);

        return $grille;
    }

    /** La formation et le niveau d'études, chacun une fois : « Bachelor Web · 2e année ». */
    private static function intitule(CampusFee $tarif, ?string $formation, bool $choix): string
    {
        $niveau = $tarif->level_label;
        if ($formation !== null) {
            // « Droit · 2e année » relié à « Droit » : le titre ne se répète pas. « Droits de l'homme » n'est pas ce titre.
            $niveau = preg_replace('/^'.preg_quote($formation, '/').'(?![\pL\pN])[\s·:–-]*/iu', '', (string) $niveau);
        }

        return implode(' · ', array_filter(match (true) {
            // La classe choisie est déjà le titre ; le niveau d'une formation, non.
            $choix => [$formation !== null && filled($niveau) ? $niveau : 'Scolarité'],
            $formation !== null => [$formation, $niveau],
            // « Autre formation · Anglais » se lit « Anglais ».
            $tarif->cycle === 'autre_formation' && filled($niveau) => [$niveau],
            default => [self::CYCLES[$tarif->cycle], $niveau],
        }, filled(...)));
    }
}
