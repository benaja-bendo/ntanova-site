<?php

namespace App\Actions\Rubriques;

use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\User;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * Une rubrique qui n'a qu'une valeur sur la page n'a qu'une demande de NTanova à la fois. La suivante la remplace, et garde
 * ce qu'elle portait et qu'elle-même ne dit pas. Une demande écrite par l'école n'entre jamais ici.
 */
final class DemandeEnAttente
{
    public const UNE_VALEUR = ['identite', 'localisation', 'enseignement', 'equipements', 'places_effectifs', 'mot_direction'];

    /** @return Collection<int,CampusSectionProposal> De la plus ancienne à la dernière. */
    public static function ouvertes(string $siteId, string $rubrique, bool $verrou = false): Collection
    {
        if (! in_array($rubrique, self::UNE_VALEUR, true)) {
            return new Collection;
        }

        return CampusSectionProposal::query()->aSuivre()->where('campus_id', $siteId)->where('section', $rubrique)
            ->where(fn (Builder $q) => $q->whereNull('membership_id')->orWhereNotNull('confirmation_due_at'))
            ->orderBy('created_at')->orderBy('id')->when($verrou, fn (Builder $q) => $q->lockForUpdate())->get();
    }

    /** Ce que la dernière demande veut écrire ; rien si elle retire.
     * @param  Collection<int,CampusSectionProposal>  $ouvertes
     * @return array<string,mixed>|null
     */
    public static function contenu(Collection $ouvertes): ?array
    {
        $derniere = $ouvertes->last();

        return $derniere?->operation === 'enregistrer' ? $derniere->payload['apres'] : null;
    }

    /**
     * La nouvelle demande, complétée par celle qu'elle remplace : ce que le formulaire n'a pas envoyé, et ce qu'un relais a vu.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $champs  Ce qui a été envoyé.
     * @param  array<string,mixed>  $attente
     * @return array<string,mixed>
     */
    public static function reprendre(Campus $site, string $rubrique, array $payload, array $champs, bool $surPlace, array $attente): array
    {
        $apres = match ($rubrique) {
            'identite' => array_diff_key($attente, $champs) + $payload['apres'],
            'localisation' => self::lieu($site, $payload['apres'], $champs, $surPlace, $attente),
            'enseignement' => $surPlace ? self::niveaux($site, $payload, $attente) : $payload['apres'],
            'equipements' => self::equipements($payload['apres'], $surPlace, $attente),
            'places_effectifs' => ContenuRubrique::annoncesReprises($payload['apres'], $champs, $attente),
            default => $payload['apres'],
        };
        if ($rubrique === 'identite') {
            $commun = Arr::except($apres, 'label');
            $payload['touche_commun'] = $commun != $site->institution->only(array_keys($commun));
        }

        return ['apres' => $apres] + $payload;
    }

    /** @param Collection<int,CampusSectionProposal> $anciennes */
    public static function remplacer(Collection $anciennes, User $agent): void
    {
        foreach ($anciennes as $ancienne) {
            $ancienne->status = 'remplacee';
            $ancienne->revision++;
            $ancienne->save();
            $ancienne->tracer($agent, 'remplacer');
        }
    }

    /**
     * Des demandes empilées avant cette règle : celles qu'une suivante réécrit en entier ne paraîtront jamais.
     *
     * @param  Collection<int,CampusSectionProposal>  $demandes  De la plus ancienne à la dernière.
     * @return Collection<int,CampusSectionProposal>
     */
    public static function couvertes(Collection $demandes): Collection
    {
        return $demandes->filter(fn (CampusSectionProposal $ancienne, int $rang): bool => in_array($ancienne->section, self::UNE_VALEUR, true)
            && $demandes->slice($rang + 1)->contains(fn (CampusSectionProposal $suivante): bool => $suivante->section === $ancienne->section && self::couvre($suivante->payload, $ancienne)))
            ->values();
    }

    /** @param array<string,mixed> $suivante */
    private static function couvre(array $suivante, CampusSectionProposal $ancienne): bool
    {
        return match ($ancienne->section) {
            'identite' => $suivante['touche_commun'] || ! $ancienne->payload['touche_commun'],
            'localisation' => isset($suivante['apres']['surveyed_at']) || ! isset($ancienne->payload['apres']['surveyed_at']),
            'enseignement' => ! ContenuRubrique::cyclesSeuls($suivante) || ContenuRubrique::cyclesSeuls($ancienne->payload),
            'equipements' => array_diff(ContenuRubrique::equipementsVises($ancienne->payload), ContenuRubrique::equipementsVises($suivante)) === [],
            default => true,
        };
    }

    /** Ce que l'écran dit avant l'envoi : l'école a peut-être déjà reçu cette demande, ou l'a confirmée.
     * @param  Collection<int,CampusSectionProposal>  $ouvertes
     */
    public static function annonce(Collection $ouvertes): ?string
    {
        $derniere = $ouvertes->last();
        if ($derniere === null) {
            return null;
        }
        if ($derniere->operation === 'retirer') {
            return 'Une demande de retrait attend déjà pour cette rubrique. Ton envoi la remplacera'.($derniere->assistee() ? ', et l’école devra confirmer la nouvelle.' : '.');
        }

        return match (true) {
            $derniere->status === 'confirmee' => 'L’école a confirmé une correction de cette rubrique, pas encore publiée. Le formulaire reprend cette demande : si tu l’envoies, l’école devra confirmer la nouvelle.',
            $derniere->assistee() => 'L’école a déjà reçu une correction de cette rubrique. Le formulaire reprend cette demande : si tu l’envoies, l’école n’aura que la nouvelle à confirmer.',
            CampusSectionProposal::query()->whereKey($derniere->id)->whereRaw(CampusPublicationProposal::contient('campus_section_proposals.id'))->exists() => 'L’école a reçu la page avec cette demande. Le formulaire reprend cette demande : si tu l’envoies, il faudra préparer la page de nouveau, et l’école la relira.',
            default => 'Une demande attend déjà pour cette rubrique. Le formulaire reprend cette demande, et ton envoi la remplacera.',
        };
    }

    /** La page dit déjà ce qui vient d'être écrit : comment renoncer à la demande qui attend. */
    public static function renoncer(CampusSectionProposal $attente, User $agent): string
    {
        $decide = $agent->peutEnInterne('decider');

        return 'La page dit déjà cela, mais une demande attend avec autre chose. Pour y renoncer, '.match (true) {
            $attente->author_id === $agent->id, $attente->assistee() && $decide => 'annule-la dans « Suivi des propositions », plus bas.',
            $attente->status === 'envoyee' && $decide => 'refuse-la dans « Suivi des propositions », plus bas.',
            default => 'demande à la personne qui l’a écrite de l’annuler.',
        };
    }

    /**
     * Un relevé renvoie la valeur de la page pour ce que le relais n'a pas vu : là, la demande en attente reste.
     *
     * @param  array<string,mixed>  $apres
     * @param  array<string,mixed>  $champs
     * @param  array<string,mixed>  $attente
     * @return array<string,mixed>
     */
    private static function lieu(Campus $site, array $apres, array $champs, bool $surPlace, array $attente): array
    {
        foreach (['city', 'district', 'neighbourhood', 'landmark'] as $cle) {
            if (! array_key_exists($cle, $champs) || ($surPlace && $apres[$cle] === $site->$cle)) {
                $apres[$cle] = $attente[$cle];
            }
        }
        $position = array_flip(['latitude', 'longitude', 'position_source']);
        if ($surPlace ? ! isset($champs['located_at']) : ! array_key_exists('latitude', $champs)) {
            $apres = array_intersect_key($attente, $position) + $apres;
        }
        // Le jour de la visite reste vrai ; celui de la position ne vaut que si elle n'a pas bougé.
        $dates = ['surveyed_at' => true] + (array_intersect_key($apres, $position) == array_intersect_key($attente, $position) ? ['located_at' => true] : []);

        return $apres + array_intersect_key($attente, $dates);
    }

    /**
     * Le relais n'ajoute ou ne retire que des niveaux : ils s'appliquent à la demande en attente, qui garde le reste.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $attente
     * @return array<string,mixed>
     */
    private static function niveaux(Campus $site, array $payload, array $attente): array
    {
        $page = $site->cycles()->actifs()->pluck('cycle')->all();
        $vus = $payload['apres']['cycles'];
        $voulus = [...array_diff($attente['cycles'], array_diff($page, $vus)), ...array_diff($vus, $page)];
        $reste = ContenuRubrique::cyclesSeuls(['apres' => $attente]) ? $payload['apres'] : $attente;

        return ['cycles' => array_values(array_intersect(array_keys(Enseignement::CYCLES), $voulus))] + $reste;
    }

    /**
     * Chaque équipement compte à part : le dernier mot sur chacun. Vu sur place et laissé tel quel, il le reste.
     *
     * @param  array<string,mixed>  $apres
     * @param  array<string,mixed>  $attente
     * @return array<string,mixed>
     */
    private static function equipements(array $apres, bool $surPlace, array $attente): array
    {
        $parCle = fn (array $faits): array => array_combine(array_map(ContenuRubrique::cleEquipement(...), $faits), $faits);
        [$faits, $retires] = [$parCle($attente['facts']), $parCle($attente['retires'])];
        foreach ($parCle($apres['facts']) as $cle => $fait) {
            $ancien = $faits[$cle] ?? null;
            $intact = ! $surPlace && $ancien !== null && Arr::only($ancien, ['value', 'note']) == Arr::only($fait, ['value', 'note'])
                && ($ancien['source'] === 'terrain' || $ancien['observed_on'] === $fait['observed_on']);
            $faits[$cle] = $intact ? $ancien : $fait;
            unset($retires[$cle]);
        }
        foreach ($parCle($apres['retires']) as $cle => $retire) {
            unset($faits[$cle]);
            $retires[$cle] = $retire;
        }

        return ['facts' => array_values($faits), 'retires' => array_values($retires)] + $apres;
    }
}
