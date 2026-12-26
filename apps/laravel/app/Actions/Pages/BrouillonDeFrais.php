<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\PublicationAgreement;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Les prix qu'une école prépare, un à la fois. Rien n'est envoyé ici : la préparation reste dans la session de la personne,
 * pour qu'une page rechargée ou une erreur n'efface rien. L'envoi repasse par FraisPublics et par l'accord, sans exception.
 */
final readonly class BrouillonDeFrais
{
    public const MAXIMUM = 60;

    /** La réponse « ni l'un ni l'autre » : la personne écrit elle-même sa classe. */
    public const AUTRE = 'autre';

    private const CHAMPS = ['cycle', 'annee', 'classe', 'mode', 'montant', 'maximum', 'periode', 'detail', 'mois', 'inscription', 'reinscription', 'cantine', 'periode_cantine', 'conditions'];

    private const MONTANTS = ['montant', 'maximum', 'inscription', 'reinscription', 'cantine'];

    public function __construct(private Session $session) {}

    /** @return array{tarifs:list<array<string,mixed>>,base:string}|null */
    public function lire(Campus $site): ?array
    {
        return $this->session->get($this->cle($site));
    }

    /** @param list<array<string,mixed>> $tarifs */
    public function garder(Campus $site, array $tarifs, string $base): void
    {
        $this->session->put($this->cle($site), compact('tarifs', 'base'));
    }

    /**
     * Les prix que la page montre, en une empreinte : une préparation retient celle dont elle est partie. Les mêmes prix
     * republiés gardent la même empreinte, il n'y a alors rien à choisir.
     */
    public function base(Campus $site, ?PublicationAgreement $enLigne): string
    {
        return hash('sha256', json_encode(array_map(FraisPublics::texte(...), $enLigne->payload['tarifs'] ?? $this->anciens($site)), JSON_THROW_ON_ERROR));
    }

    /** D'où part un envoi qu'on reprend : la page d'aujourd'hui, sauf si d'autres prix y ont paru depuis. */
    public function baseDe(PublicationAgreement $envoi, Campus $site, ?PublicationAgreement $enLigne): string
    {
        return $enLigne?->published_at?->isAfter($envoi->agreed_at) ? 'depassee' : $this->base($site, $enLigne);
    }

    public function oublier(Campus $site): void
    {
        $this->session->forget($this->cle($site));
    }

    /**
     * Ce que l'école propose vraiment sur ce site : ses formations, puis ses niveaux.
     *
     * @return array<string,string> « cycle|classe » et ce qui se lit
     */
    public function choix(Campus $site): array
    {
        $choix = [];
        foreach (CampusProgram::query()->actifs()->where('campus_id', $site->id)->orderBy('title')->get(['title', 'cycle']) as $formation) {
            // Une classe tient en 40 caractères : un nom plus long s'écrit à la main, il ne se coupe pas.
            if (mb_strlen($formation->title) <= 40) {
                $choix[$formation->cycle.'|'.$formation->title] = $formation->title;
            }
        }
        foreach (array_intersect_key(FraisPublics::CYCLES, array_flip($this->cycles($site))) as $cycle => $titre) {
            $choix[$cycle.'|'] = $cycle === 'autre_formation' ? 'Toutes les formations' : $titre.', toutes les classes';
        }

        return $choix;
    }

    /** @return list<string> */
    public function cycles(Campus $site): array
    {
        return array_values($site->cycles()->whereNull('retired_at')->pluck('cycle')->all());
    }

    /** @return list<array<string,mixed>> Les prix repris de l'ancien site, tels que la page les montre. */
    public function anciens(Campus $site): array
    {
        return array_values(CampusFee::query()->actifs()->where('campus_id', $site->id)->orderBy('id')->get()->map(fn (CampusFee $prix): array => $prix->ligne())->all());
    }

    /** « Primaire · CP », ou le nom du cours seul quand il se suffit.
     * @param  array<string,mixed>  $ligne
     */
    public static function nom(array $ligne): string
    {
        $cycle = FraisPublics::CYCLES[$ligne['cycle'] ?? ''] ?? 'Classe à préciser';

        return blank($ligne['classe'] ?? null) ? $cycle : ($ligne['cycle'] === 'autre_formation' ? '' : $cycle.' · ').$ligne['classe'];
    }

    /** Ce prix tel que les familles le liront, ou rien s'il lui manque quelque chose.
     * @param  array<string,mixed>  $ligne
     * @return list<string>|null
     */
    public static function phrase(array $ligne): ?array
    {
        try {
            $valide = FraisPublics::valider(['tarifs' => [$ligne]])['tarifs'][0];

            return ['Année '.$valide['annee'], ...FraisPublics::prix($valide)];
        } catch (ValidationException) {
            return null;
        }
    }

    /** L'année scolaire en cours au Congo : elle commence en octobre, les inscriptions en été. */
    public static function annee(): string
    {
        $jour = now('Africa/Brazzaville');
        $debut = $jour->month >= 7 ? $jour->year : $jour->year - 1;

        return $debut.'-'.($debut + 1);
    }

    /**
     * Le formulaire d'un seul prix, rendu comme une ligne de l'accord. Une précision qui ne sert plus (un maximum sans
     * fourchette) ne part pas ; tout le reste est jugé par FraisPublics, et chaque refus se lit près de son champ.
     *
     * @param  array<string,mixed>  $saisie
     * @return array<string,mixed>
     */
    public function ligne(array $saisie, Campus $site): array
    {
        $lire = fn (string $champ): ?string => is_scalar($saisie[$champ] ?? null) && trim((string) $saisie[$champ]) !== '' ? Str::squish((string) $saisie[$champ]) : null;
        $ligne = array_combine(self::CHAMPS, array_map($lire, self::CHAMPS));
        foreach (self::MONTANTS as $champ) {
            $ligne[$champ] = self::montant($ligne[$champ]);
        }
        [$ligne['cycle'], $ligne['classe']] = $lire('choix') === self::AUTRE
            ? [$lire('autre_cycle') ?? (count($cycles = $this->cycles($site)) === 1 ? $cycles[0] : null), $lire('autre_classe')]
            : array_pad(explode('|', $lire('choix') ?? '', 2), 2, null);
        $ligne['classe'] = $ligne['classe'] ?: null;
        $ligne['mode'] ??= 'exact';
        $ligne['maximum'] = $ligne['mode'] === 'fourchette' ? $ligne['maximum'] : null;
        $ligne['detail'] = $ligne['periode'] === 'autre' ? $ligne['detail'] : null;
        $ligne['mois'] = $ligne['periode'] === 'mois' ? $ligne['mois'] : null;
        $ligne['periode_cantine'] = $ligne['cantine'] === null ? null : $ligne['periode_cantine'];

        $erreurs = [];
        if ($ligne['cycle'] === null || ! isset(FraisPublics::CYCLES[$ligne['cycle']])) {
            $erreurs[$lire('choix') === self::AUTRE ? 'prix.autre_cycle' : 'prix.choix'] = $lire('choix') === self::AUTRE ? 'Choisissez le niveau de cette classe.' : 'Choisissez le cours ou la classe.';
        } elseif ($lire('choix') === self::AUTRE && $ligne['classe'] === null) {
            $erreurs['prix.autre_classe'] = 'Écrivez le nom de la classe ou du cours, par exemple CM2.';
        }
        foreach (array_filter(['montant' => true, 'maximum' => $ligne['mode'] === 'fourchette', 'inscription' => $ligne['inscription'] !== null, 'reinscription' => $ligne['reinscription'] !== null, 'cantine' => $ligne['cantine'] !== null]) as $champ => $_) {
            if ($ligne[$champ] === null || ! ctype_digit($ligne[$champ])) {
                $erreurs['prix.'.$champ] = 'Écrivez ce prix en chiffres, par exemple 15 000.';
            } elseif (strlen($ligne[$champ]) > 8 || (int) $ligne[$champ] > 50_000_000) {
                $erreurs['prix.'.$champ] = 'Ce prix est trop grand. Vérifiez les zéros.';
            }
        }
        $erreurs += array_filter([
            'prix.periode' => $ligne['periode'] === null ? 'Dites si ce prix est par mois, par trimestre ou par année.' : null,
            'prix.annee' => $ligne['annee'] === null ? 'Écrivez l’année scolaire, par exemple '.self::annee().'.' : null,
        ]);
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }
        try {
            return FraisPublics::valider(['tarifs' => [$ligne]])['tarifs'][0];
        } catch (ValidationException $refus) {
            throw ValidationException::withMessages(collect($refus->errors())->mapWithKeys(function (array $messages, string $cle) use ($lire): array {
                $champ = Str::after($cle, 'tarifs.0.');

                return ['prix.'.($champ === 'classe' && $lire('choix') === self::AUTRE ? 'autre_classe' : $champ) => $messages];
            })->all());
        }
    }

    /**
     * Le même prix pour d'autres classes, sans repasser par le formulaire.
     *
     * @param  array<string,mixed>  $ligne
     * @param  array<mixed>  $classes
     * @return list<array<string,mixed>>
     */
    public function copier(array $ligne, array $classes, ?string $autre, Campus $site): array
    {
        $permis = $this->choix($site);
        $copies = [];
        foreach ($classes as $choix) {
            if (is_string($choix) && isset($permis[$choix])) {
                [$cycle, $classe] = explode('|', $choix, 2);
                $copies[] = ['cycle' => $cycle, 'classe' => $classe ?: null] + $ligne;
            }
        }
        // Les autres classes s'écrivent à la suite : « CE1, CE2 ».
        foreach (array_filter(array_map(Str::squish(...), explode(',', (string) $autre))) as $classe) {
            $copies[] = ['classe' => $classe] + $ligne;
        }
        if ($copies === []) {
            throw ValidationException::withMessages(['classes' => 'Choisissez au moins une classe, ou écrivez son nom.']);
        }
        if (collect($copies)->contains(fn (array $copie): bool => mb_strlen((string) $copie['classe']) > 40)) {
            throw ValidationException::withMessages(['autres_classes' => 'Un nom de classe est trop long : 40 caractères au plus. Séparez les classes par une virgule.']);
        }

        return $copies;
    }

    /** Les lignes reçues d'un formulaire : des textes courts, rien d'autre. L'envoi les contrôle vraiment.
     * @return list<array<string,mixed>>
     */
    public static function propres(mixed $tarifs): array
    {
        return array_values(array_map(
            fn (array $ligne): array => array_filter(array_map(fn (mixed $v): ?string => is_scalar($v) ? Str::limit((string) $v, 400, '') : null, array_intersect_key($ligne, array_flip(self::CHAMPS))), fn (?string $v): bool => $v !== null && $v !== ''),
            array_slice(array_filter(is_array($tarifs) ? $tarifs : [], is_array(...)), 0, self::MAXIMUM + 1),
        ));
    }

    /** « 15 000 », « 15.000 » et « 15000 FCFA » disent le même prix ; « 15,5 » reste tel quel et sera refusé. */
    private static function montant(?string $brut): ?string
    {
        if ($brut === null) {
            return null;
        }
        $nu = trim((string) preg_replace('/\s*(?:fcfa|cfa|frs?|f)\.?$/iu', '', $brut));

        return preg_match('/^\d{1,3}(?:[\s.\x{A0}\x{202F}]\d{3})+$/u', $nu) === 1 ? (string) preg_replace('/\D+/u', '', $nu) : $nu;
    }

    private function cle(Campus $site): string
    {
        return 'prix_prepares.'.$site->id;
    }
}
