<?php

namespace App\Actions\Relais;

use App\Actions\Ecoles\AlertesReleve;
use App\Actions\Ecoles\LireReleve;
use App\Actions\Pages\FraisPublics;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\RelayPayoutCredit;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ce qu'un relevé accepté fait gagner à son auteur : la règle du 1er novembre 2026, à un seul endroit.
 * L'écran la montre, l'acceptation la relit. La personne qui accepte garde le dernier mot ; le relais n'en lit rien.
 *
 * @phpstan-import-type Releve from LireReleve
 *
 * @phpstan-type Gain array{nom:?string, refus:?string, propose:bool, tient:list<string>, manque:list<string>, lu:string}
 */
final class GainDuReleve
{
    public const MONTANT = 500;

    public function __construct(private GererPaieRelais $paie) {}

    /**
     * @param  Releve  $releve
     * @param  ?Campus  $connue  L'école déjà enregistrée à laquelle le relevé se rattache ; rien pour une école nouvelle.
     * @param  ?User  $lecteur  Le nom du relais ne se montre qu'à qui le voit déjà.
     * @return Gain
     */
    public function evaluer(SchoolReport $item, array $releve, ?Campus $connue, ?User $lecteur = null): array
    {
        $enseigne = $item->photos()->where('role', 'signboard')->exists();
        $metres = $releve['precision'] === null ? null : (int) ceil($releve['precision']);
        $points = [
            [$enseigne, 'enseigne en photo', 'Pas de photo de l’enseigne'],
            [$releve['nom'] !== null, 'nom relevé', 'Nom de l’école non relevé'],
            [$releve['position'] !== null && $metres !== null && $metres <= AlertesReleve::METRES_PRECIS, 'position à '.$metres.' m', match (true) {
                $releve['position'] === null => 'Aucune position',
                $metres === null => 'Position sans précision connue',
                default => 'Position à '.$metres.' m : au-delà de '.AlertesReleve::METRES_PRECIS.' m',
            }],
            [$connue === null, 'école nouvelle', $connue?->publication === Publication::Publiee
                ? 'École déjà en ligne : elle n’est pas nouvelle' : 'École déjà enregistrée : elle n’est pas nouvelle'],
        ];
        $manque = array_values(array_map(fn (array $point): string => $point[2], array_filter($points, fn (array $point): bool => ! $point[0])));
        $refus = match (true) {
            $releve['visite_type'] === 'correction' => 'Une correction ne se compte jamais : le gain vient du relevé qu’elle reprend.',
            $item->auteur === null => 'Ce relevé n’a plus de compte de relais.',
            $this->compte($item) !== null => 'Ce relevé a déjà été compté.',
            default => null,
        };

        return [
            'nom' => $lecteur?->voitContactsPrives() ? $item->auteur?->name : null,
            'refus' => $refus,
            'propose' => $refus === null && $manque === [],
            'tient' => array_values(array_map(fn (array $point): string => $point[1], array_filter($points, fn (array $point): bool => $point[0]))),
            'manque' => $manque,
            'lu' => md5(implode('|', [$refus, ...$manque])),
        ];
    }

    /**
     * Relu dans la même transaction que l'acceptation, le relevé tenu : il ne se compte qu'une fois.
     *
     * @param  Releve  $releve
     * @param  array<string,mixed>  $champs
     */
    public function crediter(User $acteur, SchoolReport $item, array $releve, ?Campus $connue, array $champs): ?RelayPayoutCredit
    {
        $gain = $this->evaluer($item, $releve, $connue);
        // Une photo peut arriver du téléphone pendant que l'écran est ouvert.
        if (filled($champs['gain_lu'] ?? null) && $champs['gain_lu'] !== $gain['lu']) {
            throw ValidationException::withMessages(['crediter_relais' => 'Le relevé a changé pendant ta lecture : relis ce qui sera compté.']);
        }
        if (empty($champs['crediter_relais']) || $gain['refus'] !== null) {
            return null;
        }
        $montant = (int) ($champs['montant_relais'] ?? self::MONTANT);
        $raison = 'Relevé accepté : '.Str::limit($item->school_name, 110).($gain['propose'] && $montant === self::MONTANT ? '' : ' · choisi hors règle');

        return $this->paie->enregistrerGainInterne($acteur, $item->author_id, 'releve', $item->id, $montant, now('Africa/Brazzaville')->toDateString(), $raison);
    }

    /** Ce qui vient d'être compté, dit à la personne qui accepte. */
    public function dire(SchoolReport $item, User $lecteur): string
    {
        $montant = $this->compte($item)?->amount_xaf;

        return $montant === null ? ' Rien n’a été compté au relais.' : ' '.FraisPublics::argent($montant).' comptés '.($lecteur->voitContactsPrives() ? 'à '.$item->auteur?->name : 'au relais').'.';
    }

    private function compte(SchoolReport $item): ?RelayPayoutCredit
    {
        // Le gain repris de l'ancien site vise un relevé d'une autre table : son identifiant ne se compare pas à celui-ci.
        return RelayPayoutCredit::query()->actifs()->where('origin', 'laravel')->where('kind', 'releve')->where('source_id', $item->id)->first();
    }
}
