<?php

namespace App\Actions\Pages;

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
            $erreur = match (true) {
                ($ligne['mode'] === 'fourchette') !== isset($ligne['maximum']) || (isset($ligne['maximum']) && $ligne['maximum'] <= $ligne['montant']) => 'Indiquez un plafond supérieur au minimum uniquement pour une fourchette.',
                ($ligne['periode'] === 'autre') !== filled($ligne['detail'] ?? null) => 'Précisez la période uniquement si vous avez choisi une autre période.',
                isset($ligne['mois']) && $ligne['periode'] !== 'mois' => 'Indiquez le nombre de mois uniquement pour un tarif mensuel.',
                isset($ligne['cantine']) !== isset($ligne['periode_cantine']) => 'Pour la cantine, donnez à la fois le prix et la période.',
                default => null,
            };
            if ($erreur) {
                throw ValidationException::withMessages(["tarifs.$i" => 'Ligne '.($i + 1).'. '.$erreur]);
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

    /** @param array<string,mixed> $ligne */
    public static function texte(array $ligne): string
    {
        $argent = fn ($n) => number_format((int) $n, 0, ',', ' ').' FCFA';
        $montant = match ($ligne['mode']) {
            default => throw new \InvalidArgumentException('Présentation du tarif inconnue.'),
            'exact' => $argent($ligne['montant']),
            'minimum' => 'À partir de '.$argent($ligne['montant']),
            'fourchette' => 'De '.$argent($ligne['montant']).' à '.$argent($ligne['maximum']),
        };
        $contexte = self::CYCLES[$ligne['cycle']].(filled($ligne['classe'] ?? null) ? ' · '.$ligne['classe'] : '').' · '.$ligne['annee'];
        $periode = $ligne['periode'] === 'autre' ? $ligne['detail'] : 'par '.self::PERIODES[$ligne['periode']];
        $parts = [$contexte, $montant.' '.$periode];
        if (isset($ligne['mois'])) {
            $parts[] = $ligne['mois'].((int) $ligne['mois'] === 1 ? ' mois facturé' : ' mois facturés');
        }
        foreach (['inscription' => 'Inscription', 'reinscription' => 'Réinscription'] as $champ => $titre) {
            if (isset($ligne[$champ])) {
                $parts[] = $titre.' '.$argent($ligne[$champ]);
            }
        }
        if (isset($ligne['cantine'])) {
            $parts[] = 'Cantine '.$argent($ligne['cantine']).' par '.self::CANTINE[$ligne['periode_cantine']];
        }
        if (filled($ligne['conditions'] ?? null)) {
            $parts[] = $ligne['conditions'];
        }

        return implode(' · ', $parts);
    }
}
