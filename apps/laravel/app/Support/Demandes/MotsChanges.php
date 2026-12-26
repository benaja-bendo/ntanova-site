<?php

namespace App\Support\Demandes;

/** Ce qui change entre deux textes, mot par mot. Rien n'est coupé : les morceaux mis bout à bout redonnent chaque texte. */
final class MotsChanges
{
    /** En dessous, les deux valeurs côte à côte se lisent d'un regard. */
    private const COURT = 6;

    /** Au-delà, comparer mot à mot coûterait trop. Aucun texte de la page n'est aussi long. */
    private const LONG = 600;

    /** Sous cette part de mots communs, tout serait marqué : autant ne rien marquer. */
    private const COMMUN = 0.4;

    /** @return array{list<array{string, bool}>, list<array{string, bool}>}|null Pour chaque texte : un morceau, et s'il change. */
    public static function entre(mixed $avant, mixed $apres): ?array
    {
        if (! is_string($avant) || ! is_string($apres) || $avant === $apres) {
            return null;
        }
        [$a, $b] = [self::mots($avant), self::mots($apres)];
        [$n, $m] = [count($a), count($b)];
        if (min($n, $m) < self::COURT || max($n, $m) > self::LONG) {
            return null;
        }
        [$mots, $autres] = [array_map(trim(...), $a), array_map(trim(...), $b)];
        // La plus longue suite de mots communs, lue depuis la fin.
        $suite = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $suite[$i][$j] = $mots[$i] === $autres[$j] ? $suite[$i + 1][$j + 1] + 1 : max($suite[$i + 1][$j], $suite[$i][$j + 1]);
            }
        }
        if ($suite[0][0] < self::COMMUN * max($n, $m)) {
            return null;
        }
        $change = [array_fill(0, $n, true), array_fill(0, $m, true)];
        for ($i = $j = 0; $i < $n && $j < $m;) {
            if ($mots[$i] === $autres[$j]) {
                $change[0][$i++] = $change[1][$j++] = false;
            } elseif ($suite[$i + 1][$j] >= $suite[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return [self::morceaux($a, $change[0]), self::morceaux($b, $change[1])];
    }

    /** @return list<string> Chaque mot garde les espaces et les retours à la ligne qui le suivent. */
    private static function mots(string $texte): array
    {
        preg_match_all('/^\s+|\S+\s*/u', $texte, $trouves);

        return $trouves[0];
    }

    /**
     * Les mots voisins de même sorte se rejoignent ; l'espace qui suit un changement reste hors de la marque.
     *
     * @param  list<string>  $mots
     * @param  list<bool>  $change
     * @return list<array{string, bool}>
     */
    private static function morceaux(array $mots, array $change): array
    {
        $morceaux = [];
        foreach ($mots as $rang => $mot) {
            $nu = rtrim($mot);
            $parts = $change[$rang] && ! ($change[$rang + 1] ?? false) ? [[$nu, true], [substr($mot, strlen($nu)), false]] : [[$mot, $change[$rang]]];
            foreach ($parts as [$texte, $marque]) {
                $dernier = count($morceaux) - 1;
                if ($texte === '') {
                    continue;
                }
                if ($dernier >= 0 && $morceaux[$dernier][1] === $marque) {
                    $morceaux[$dernier][0] .= $texte;
                } else {
                    $morceaux[] = [$texte, $marque];
                }
            }
        }

        return $morceaux;
    }
}
