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

    /** Les signes qui ferment un mot ou une phrase. */
    private const FIN = '[.,;:!?…»”")\]]';

    /** @return array{list<array{string, bool}>, list<array{string, bool}>}|null Pour chaque texte : un morceau, et s'il change. */
    public static function entre(mixed $avant, mixed $apres): ?array
    {
        if (! is_string($avant) || ! is_string($apres) || $avant === $apres) {
            return null;
        }
        [$a, $b] = [self::mots($avant), self::mots($apres)];
        [$n, $m] = [count($a), count($b)];
        [$mots, $autres] = [array_map(mb_trim(...), $a), array_map(mb_trim(...), $b)];
        // Les signes se comparent, mais seuls les mots disent si un texte est long, ou proche d'un autre.
        [$plein, $autrePlein] = [array_filter($mots, self::plein(...)), array_filter($autres, self::plein(...))];
        if (min(count($plein), count($autrePlein)) < self::COURT || max($n, $m) > self::LONG) {
            return null;
        }
        // La plus longue suite de mots communs, lue depuis la fin.
        $suite = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $suite[$i][$j] = $mots[$i] === $autres[$j] ? $suite[$i + 1][$j + 1] + 1 : max($suite[$i + 1][$j], $suite[$i][$j + 1]);
            }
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
        $communs = count(array_filter(array_keys($plein), fn (int $rang): bool => ! $change[0][$rang]));
        if ($communs < self::COMMUN * max(count($plein), count($autrePlein)) || ! in_array(true, [...$change[0], ...$change[1]], true)) {
            return null;
        }

        return [self::morceaux($a, $change[0]), self::morceaux($b, $change[1])];
    }

    private static function plein(string $mot): bool
    {
        return preg_match('/^'.self::FIN.'*$/u', $mot) !== 1;
    }

    /**
     * Chaque mot garde les espaces et les retours à la ligne qui le suivent. Les signes qui le ferment forment des morceaux à part ;
     * ceux du milieu restent : « l’école », « 3,5 ».
     *
     * @return list<string>
     */
    private static function mots(string $texte): array
    {
        $fin = self::FIN;
        preg_match_all("/^\\s+|\\S*(?!{$fin})\\S(?={$fin}+(?:\\s|$))|{$fin}(?={$fin}*(?:\\s|$))\\s*|\\S+\\s*/u", $texte, $trouves);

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
            $nu = mb_rtrim($mot);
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
