<?php

namespace App\Support;

use App\Actions\Pages\FraisPublics;
use App\Models\CampusProgram;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class Enseignement
{
    public const CYCLES = FraisPublics::CYCLES;

    public const NIVEAUX = ['M' => ['creche', 'maternelle'], 'P' => ['primaire'], 'C' => ['college'], 'L' => ['lycee'], 'T' => ['technique'], 'S' => ['superieur', 'autre_formation']];

    public const TYPES = ['privee' => 'Privé', 'publique' => 'Public', 'confessionnelle' => 'Confessionnel', 'communautaire' => 'Communautaire', 'autre' => 'Autre statut'];

    public const DIPLOMES = [
        'cepe' => 'CEPE', 'bepc' => 'BEPC', 'bac' => 'Baccalauréat', 'bt' => 'BT', 'bts' => 'BTS', 'licence' => 'Licence',
        'master' => 'Master', 'doctorat' => 'Doctorat', 'cap' => 'CAP', 'certificat' => 'Certificat', 'autre' => 'Autre diplôme',
        'ingenieur' => 'Diplôme d’ingénieur', 'bachelor' => 'Bachelor', 'dut' => 'DUT', 'cqp' => 'CQP',
    ];

    public const RYTHMES = ['jour' => 'En journée', 'soir' => 'Le soir', 'weekend' => 'Le week-end', 'matin' => 'Le matin', 'apres_midi' => 'L’après-midi'];

    public const SELECTION = ['dossier' => 'Sur dossier', 'entretien' => 'Entretien', 'dossier_entretien' => 'Dossier et entretien', 'concours' => 'Sur concours', 'autre' => 'Autre sélection'];

    public const JOURS = [1 => 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

    public static function date(CarbonInterface|string|null $jour): ?string
    {
        return $jour ? Carbon::parse($jour)->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') : null;
    }

    /**
     * Ce que lit une famille sur le début d'un groupe, selon le jour de Brazzaville.
     *
     * @param  array<string,mixed>  $groupe
     */
    public static function debutGroupe(array $groupe): ?string
    {
        if (blank($groupe['starts_on'] ?? null)) {
            return null;
        }

        return ($groupe['starts_on'] < now('Africa/Brazzaville')->toDateString() ? 'A commencé le ' : 'Commence le ').self::date($groupe['starts_on']);
    }

    /** « de Bénie », « d’Alix » : devant un nom de personne ou d'école. Un h garde « de » : rien ne dit s'il est muet. */
    public static function de(string $nom): string
    {
        return (preg_match('/^(?:[aeiou]|y(?![aeiou]))/i', Str::ascii($nom)) ? 'd’' : 'de ').$nom;
    }

    /** Un nombre et son mot, au singulier jusqu'à un comme en français : « 0 année », « 1 année », « 2 années ». */
    public static function nombre(int $nombre, string $un, string $plusieurs): string
    {
        return $nombre.' '.($nombre < 2 ? $un : $plusieurs);
    }

    /** Qui a donné un renseignement sur une formation, tel que les familles le lisent. */
    public static function provenance(?string $source): string
    {
        return match ($source) {
            'terrain' => 'Vu sur place',
            'administration' => 'D’après NTanova',
            default => 'D’après l’établissement',
        };
    }

    /** @param list<string> $cycles */
    public static function niveau(array $cycles): string
    {
        $niveau = '';
        foreach (self::NIVEAUX as $code => $liste) {
            if (array_intersect($cycles, $liste)) {
                $niveau = $code;
            }
        }

        return $niveau;
    }

    public static function duree(CampusProgram $formation): ?string
    {
        if (! $formation->duration) {
            return null;
        }
        $nombre = rtrim(rtrim(number_format((float) $formation->duration, 2, ',', ' '), '0'), ',');

        return $nombre.' '.($formation->duration_unit === 'mois' ? 'mois' : ($formation->duration >= 2 ? 'ans' : 'an'));
    }

    /** @return list<string> */
    public static function details(CampusProgram $formation): array
    {
        $titre = Str::lower($formation->title);
        $diplome = self::DIPLOMES[$formation->diploma] ?? null;
        $serie = $formation->track ? 'Série '.Str::upper($formation->track) : null;

        return array_values(array_filter([
            $diplome && ! str_contains($titre, Str::lower($diplome)) ? $diplome : null,
            $serie && ! str_contains($titre, Str::lower($serie)) ? $serie : null,
            self::duree($formation),
            ...array_intersect_key(self::RYTHMES, array_flip($formation->schedules ?? [])),
        ]));
    }

    /** La place d'une classe dans la scolarité : CP1 avant CM2, la sixième avant la terminale. Une classe inconnue passe après. */
    public static function rang(?string $classe): int
    {
        $code = str_replace([' ', '-', 'eme'], ['', '', 'e'], Str::lower(Str::ascii((string) $classe)));
        // « 3e année » d'études n'est pas la classe de 3e.
        if (preg_match('/^(\d)(?:re|ere|er|e)?annee/', $code, $annee)) {
            return 20 + (int) $annee[1];
        }
        foreach (['cp1', 'cp2', 'ce1', 'ce2', 'cm1', 'cm2', '6e', '5e', '4e', '3e', '2nde', 'seconde', '1re', '1ere', 'premiere', 'terminale'] as $rang => $debut) {
            if (str_starts_with($code, $debut)) {
                return $rang;
            }
        }

        return $code === '' ? -1 : 99;
    }

    /** « 18 h », « 18 h 30 » : une heure comme on la dit. */
    public static function heure(string $heure): string
    {
        [$h, $m] = explode(':', $heure);

        return (int) $h."\u{A0}h".($m === '00' ? '' : "\u{A0}".$m);
    }

    /** « Mardi et jeudi de 18 h à 20 h » : les jours qui ont les mêmes heures se disent ensemble.
     * @param  list<array{day:int,start:string,end:string}>  $creneaux
     * @return list<string>
     */
    public static function semaine(array $creneaux): array
    {
        return array_values(collect($creneaux)->groupBy(fn (array $c): string => $c['start'].'|'.$c['end'])->map(function (Collection $memes): string {
            $jours = $memes->map(fn (array $c): string => Str::lower(self::JOURS[$c['day']]))->join(', ', ' et ');

            return Str::ucfirst($jours).' de '.self::heure($memes->first()['start']).' à '.self::heure($memes->first()['end']);
        })->all());
    }
}
