<?php

namespace App\Actions\Formations;

use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Illuminate\Support\Arr;

/** La formation ou le groupe qu'une proposition modifierait, et rien d'autre. */
final class ElementFormation
{
    public function conflit(ProgramProposal $item): ?ConflitElement
    {
        if ($item->operation === 'creer') {
            return null;
        }
        $formation = CampusProgram::query()->actifs()->where('campus_id', $item->campus_id)->find($item->program_id);
        $avant = $item->payload['avant'] ?? null;
        if (! $formation) {
            return new ConflitElement($avant['title'] ?? $item->formation->title ?? 'Formation', 'cette formation n’y figure plus');
        }
        $enLigne = ContenuFormation::edition($formation);
        $groupe = self::groupe($enLigne, $item->session_code);
        $ancienGroupe = self::groupe($avant, $item->session_code);
        if ($item->session_code !== null && $groupe === null) {
            return new ConflitElement($ancienGroupe['title'] ?? 'Groupe de cours', 'ce groupe n’y figure plus');
        }
        if ($avant === null) {
            // Question encore en préparation : la réponse sera rédigée sur la version en ligne.
            return null;
        }

        return match ($item->operation) {
            'corriger' => ConflitElement::entre($avant['title'], Arr::except($avant, 'sessions'), Arr::except($enLigne, 'sessions'), fn (): string => $this->offre($formation)),
            'retirer' => ConflitElement::entre($avant['title'], $avant, $enLigne, fn (): string => $this->offre($formation)),
            'modifier_groupe', 'retirer_groupe' => ConflitElement::entre($ancienGroupe['title'] ?? 'Groupe de cours', ['groupe' => $ancienGroupe], ['groupe' => $groupe], fn (): string => $this->seances($groupe)),
            default => null,
        };
    }

    /**
     * Repose la demande sur la version en ligne quand une autre partie de la formation a changé depuis :
     * publier un groupe n'efface jamais un autre groupe, ni une correction du titre. À n'appeler que sans conflit.
     *
     * @return array<string,mixed>
     */
    public function recaler(ProgramProposal $item, CampusProgram $formation): array
    {
        $contenu = $item->payload;
        $enLigne = ContenuFormation::edition($formation);
        $apres = $contenu['apres'];
        $sessions = $enLigne['sessions'];
        $contenu['apres'] = match ($item->operation) {
            'corriger' => ['sessions' => $sessions] + $apres,
            'ajouter_groupe' => ['sessions' => [...$sessions, Arr::last($apres['sessions'])]] + $enLigne,
            'modifier_groupe' => ['sessions' => array_map(fn (array $g): array => $g['code'] === $item->session_code ? self::groupe($apres, $g['code']) ?? $g : $g, $sessions)] + $enLigne,
            'retirer_groupe' => ['sessions' => array_values(array_filter($sessions, fn (array $g): bool => $g['code'] !== $item->session_code))] + $enLigne,
            default => $apres,
        };
        $contenu['avant'] = $enLigne;

        return $contenu;
    }

    /**
     * La formation ou le groupe visé tel qu'il est en ligne maintenant ; null s'il n'y figure plus.
     *
     * @return array<string,mixed>|null
     */
    public static function enLigne(ProgramProposal $item): ?array
    {
        $formation = CampusProgram::query()->actifs()->where('campus_id', $item->campus_id)->find($item->program_id);
        $edition = $formation ? ContenuFormation::edition($formation) : null;

        return $item->session_code === null ? $edition : self::groupe($edition, $item->session_code);
    }

    /** Ce que cette demande a changé, et cela seul, est-il toujours en ligne ? Un autre groupe publié depuis ne compte pas. */
    public static function encoreEnLigne(ProgramProposal $item, ?CampusProgram $formation): bool
    {
        if (! $formation || $item->operation === 'retirer') {
            return $formation?->retired_at !== null;
        }
        if ($formation->retired_at !== null) {
            return false;
        }
        $enLigne = ContenuFormation::edition($formation);
        $apres = $item->payload['apres'];
        if (! in_array($item->operation, ['creer', 'corriger'], true)) {
            $groupe = $item->operation === 'ajouter_groupe' ? Arr::last($apres['sessions']) : self::groupe($apres, $item->session_code);

            return $groupe == self::groupe($enLigne, $groupe['code'] ?? $item->session_code);
        }
        $avant = $item->payload['avant'] ?? [];
        $offre = Arr::except($apres, 'sessions');
        $changes = array_filter($offre, fn (mixed $valeur, string $champ): bool => ! array_key_exists($champ, $avant) || $avant[$champ] != $valeur, ARRAY_FILTER_USE_BOTH);

        return array_all($changes ?: $offre, fn (mixed $valeur, string $champ): bool => ($enLigne[$champ] ?? null) == $valeur);
    }

    /** Où l'école refait une demande dépassée : le même formulaire, ou son catalogue quand l'élément a quitté la page. */
    public function reprendre(ProgramProposal $item, Campus $site, SchoolMembership $mandat): string
    {
        return self::enLigne($item) === null
            ? AdressesEcole::formations($site, $mandat)
            : AdressesEcole::formationsPreparer($site, $item->operation, $item->program_id, $item->session_code, $mandat);
    }

    /** Le geste demandé, avec le nom du groupe quand il en vise un. */
    public static function intitule(ProgramProposal $item): string
    {
        $groupe = self::groupeVise($item);
        $nom = $groupe['avant']['title'] ?? $groupe['apres']['title'] ?? null;

        return ProgramProposal::OPERATIONS[$item->operation].($nom === null ? '' : ' « '.$nom.' »');
    }

    /** Le geste et la formation qu'il touche, pour une liste ou un historique. */
    public static function resume(ProgramProposal $item): string
    {
        $formation = $item->payload['apres']['title'] ?? $item->formation?->title;

        return self::intitule($item).($formation === null ? '' : ' : '.$formation);
    }

    /**
     * Ce que la publication changera, et rien d'autre : le seul groupe visé, ou la formation sans ses groupes.
     *
     * @return array<string,mixed>
     */
    public static function apercu(ProgramProposal $item): array
    {
        $contenu = $item->payload;
        if ($item->operation === 'corriger') {
            $contenu['avant']['sessions'] = $contenu['apres']['sessions'] = [];
        }

        return ['groupe' => self::groupeVise($item)] + $contenu;
    }

    /** @return array{formation:string,avant:array<string,mixed>|null,apres:array<string,mixed>|null}|null */
    private static function groupeVise(ProgramProposal $item): ?array
    {
        if (! in_array($item->operation, ['ajouter_groupe', 'modifier_groupe', 'retirer_groupe'], true)) {
            return null;
        }
        $apres = $item->payload['apres'] ?? null;

        return [
            'formation' => $item->formation->title,
            'avant' => self::groupe($item->payload['avant'] ?? ContenuFormation::edition($item->formation), $item->session_code),
            'apres' => $item->operation === 'ajouter_groupe' ? Arr::last($apres['sessions'] ?? []) : self::groupe($apres, $item->session_code),
        ];
    }

    /** @param array<string,mixed>|null $edition
     * @return array<string,mixed>|null
     */
    private static function groupe(?array $edition, ?string $code): ?array
    {
        return $code === null ? null : collect($edition['sessions'] ?? [])->firstWhere('code', $code);
    }

    private function offre(CampusProgram $formation): string
    {
        return implode(' · ', array_filter([$formation->title, Enseignement::CYCLES[$formation->cycle] ?? null,
            ...Enseignement::details($formation), $formation->admission_level, Enseignement::SELECTION[$formation->selection] ?? null]));
    }

    /** @param array<string,mixed> $groupe */
    private function seances(array $groupe): string
    {
        return implode(' · ', array_filter([
            $groupe['title'],
            ($groupe['full'] ?? false) ? 'groupe complet' : null,
            filled($groupe['starts_on'] ?? null) ? 'début le '.Enseignement::date($groupe['starts_on']) : null,
            ...array_map(fn (array $s): string => Enseignement::JOURS[$s['day']].' de '.str_replace(':', ' h ', $s['start']).' à '.str_replace(':', ' h ', $s['end']), $groupe['slots'] ?? []),
        ]));
    }
}
