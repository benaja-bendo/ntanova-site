<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

use InvalidArgumentException;

/** Un jour au Congo (AAAA-MM-JJ), dit comme le site Astro : « 18 déc. 2026 » (dateCourte), « 18/12 » (jourEtMois). */
final readonly class Jour
{
    private const array MOIS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    private int $annee;

    private int $mois;

    private int $jour;

    public function __construct(public string $iso)
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $parties) !== 1 || ! checkdate((int) $parties[2], (int) $parties[3], (int) $parties[1])) {
            throw new InvalidArgumentException("Jour illisible : {$iso}");
        }
        [, $annee, $mois, $jour] = $parties;
        $this->annee = (int) $annee;
        $this->mois = (int) $mois;
        $this->jour = (int) $jour;
    }

    public function court(): string
    {
        return $this->jour.' '.self::MOIS[$this->mois - 1].' '.$this->annee;
    }

    public function jourEtMois(): string
    {
        return sprintf('%02d/%02d', $this->jour, $this->mois);
    }
}
