<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\DeplacerSite;
use App\Actions\Ecoles\FusionnerBrouillons;
use App\Actions\Formations\ElementFormation;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Rubriques\CacherSurPhotoEnLigne;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Demandes\MotsDEtat;
use App\Support\Enseignement;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Qui a changé quoi, quand et pourquoi, avec les mêmes phrases dans l'historique et dans le dossier d'une école.
 * Un nom ne se lit qu'avec le droit de voir les contacts privés, une raison qu'avec le droit qui ouvre l'écran où elle est écrite.
 *
 * @phpstan-type Decision array{id: int, site: string, action: string, acteur: string, date: string, titre: string, detail: string, ecole: bool, motif: string}
 * @phpstan-type Suivi CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement|CampusPublicationProposal
 * @phpstan-type Ligne array{quoi: string, detail: string, phrase: string, pourquoi: string, sansRaison: bool, etat: string, pastille: string, quand: CarbonInterface, dit: string}
 */
final class RaconterChangement
{
    /** Ce que NTanova fait de la page entière, ou de l'école à laquelle elle appartient, sans demande à suivre. */
    public const PAGE = ['retirer', ChangerPublication::RETIREE_SUR_DEMANDE, 'rouvrir', DeplacerSite::FAIT, DeplacerSite::ANNULE, CacherSurPhotoEnLigne::GESTE, ...FusionnerBrouillons::GESTES];

    /** @var array<string, string>|null  les noms, ou rien quand la personne n'a pas le droit de les lire */
    private ?array $noms = null;

    /** @var array<string, string> */
    private array $annulees = [];

    /** @var array<string, string> */
    private array $motifs = [];

    private bool $relire = false;

    private bool $publier = false;

    /**
     * @param  array<array-key, Suivi|Decision>  $changements
     * @return array<array-key, Ligne>
     */
    public function handle(array $changements, User $lecteur): array
    {
        $this->relire = $lecteur->peutEnInterne('relire');
        $this->publier = $lecteur->peutEnInterne('publier');
        $suivis = array_filter($changements, is_object(...));
        $this->annulees = $this->annulees($suivis);
        $this->motifs = $this->publier ? $this->motifsDePublication($suivis) : [];
        $this->noms = $lecteur->voitContactsPrives() ? User::query()->whereKey(array_values(array_unique(array_filter([...$this->annulees, ...Arr::flatten(array_map(
            fn (object|array $un): array => is_array($un) ? [$un['acteur']] : array_values(Arr::only($un->getAttributes(), ['author_id', 'confirmed_by', 'decided_by', 'verified_by', 'published_by', 'closed_by'])), $changements))]))))
            ->pluck('name', 'id')->all() : null;

        return array_map(function (object|array $un): array {
            $quand = is_array($un) ? Carbon::parse($un['date']) : ($un->updated_at ?? now());

            return (is_array($un) ? $this->decision($un) : $this->suivi($un)) + ['quand' => $quand,
                'dit' => 'Le '.Enseignement::date($quand).' à '.$quand->copy()->timezone('Africa/Brazzaville')->format('G \h i')];
        }, $changements);
    }

    /**
     * Les décisions qui n'ont pas de demande : une ancienne valeur retirée, la page entière retirée ou reprise.
     *
     * @param  list<int|string>  $ids
     * @return array<int, Decision>
     */
    public static function decisions(array $ids): array
    {
        $anciennes = array_map(fn (array $retrait): array => [
            'site' => $retrait['site'], 'action' => 'ancienne', 'acteur' => $retrait['acteur'], 'date' => $retrait['date'], 'ecole' => $retrait['ecole'], 'motif' => $retrait['motif'],
            'titre' => $retrait['section']->titre().', repris de l’ancien site', 'detail' => implode(' · ', array_map($retrait['section']->affichage(...), $retrait['lignes'])),
        ], RetirerAncienneValeur::relire($ids));
        $pages = DB::table('publication_decisions')->whereIn('id', $ids)->whereIn('action', self::PAGE)->get()->mapWithKeys(fn (object $ligne): array => [(int) $ligne->id => [
            'site' => $ligne->campus_id, 'action' => $ligne->action, 'acteur' => $ligne->actor_id, 'date' => $ligne->created_at, 'ecole' => false, 'motif' => self::ouvrir($ligne->reason),
            ...self::rangement($ligne),
        ]])->all();
        $toutes = $anciennes + $pages;

        return array_combine(array_keys($toutes), array_map(fn (int $id, array $une): array => ['id' => $id] + $une, array_keys($toutes), $toutes));
    }

    /** @return array{titre: string, detail: string} */
    private static function rangement(object $ligne): array
    {
        if ($ligne->action === CacherSurPhotoEnLigne::GESTE) {
            $note = self::ouvrir($ligne->private_snapshot);

            return ['titre' => $note['photo'] ?? 'Photo', 'detail' => Enseignement::nombre($note['zones'] ?? 1, 'zone cachée', 'zones cachées')];
        }
        $fusion = in_array($ligne->action, FusionnerBrouillons::GESTES, true);
        if (! $fusion && ! in_array($ligne->action, [DeplacerSite::FAIT, DeplacerSite::ANNULE], true)) {
            return ['titre' => 'Page entière', 'detail' => ''];
        }
        $note = self::ouvrir($ligne->private_snapshot);
        $noms = $note['noms'] ?? [];

        return $fusion ? ['titre' => 'Deux fiches de la même école', 'detail' => implode(' ', [implode(' et ', array_map(fn (string $nom): string => '« '.$nom.' »', $noms)).'.', ...($note['choix'] ?? [])])]
            : ['titre' => 'École de ce lieu', 'detail' => implode(' → ', $noms)];
    }

    /** @return array<int, Decision> Les dernières d'une école. */
    public static function decisionsDuSite(Campus $site): array
    {
        return self::decisions(array_values(DB::table('publication_decisions')->where('campus_id', $site->id)->whereIn('action', [...RetirerAncienneValeur::gestes(), ...self::PAGE])
            ->orderByDesc('id')->limit(8)->pluck('id')->all()));
    }

    /**
     * @param  Decision  $une
     * @return array{quoi: string, detail: string, phrase: string, pourquoi: string, sansRaison: bool, etat: string, pastille: string}
     */
    private function decision(array $une): array
    {
        $qui = $this->qui($une['acteur'], $une['ecole']);

        return ['quoi' => $une['titre'], 'detail' => $une['detail'], 'pourquoi' => $this->publier ? $une['motif'] : '', 'sansRaison' => false, 'pastille' => in_array($une['action'], ['rouvrir', DeplacerSite::FAIT, DeplacerSite::ANNULE, ...FusionnerBrouillons::GESTES], true) ? 'pastille-attente' : 'pastille-incomplet',
            'phrase' => match ($une['action']) {
                'ancienne' => $qui.' l’a retiré de la page.',
                'rouvrir' => $qui.' a repris la page en brouillon.',
                CacherSurPhotoEnLigne::GESTE => $qui.' a caché un numéro ou un visage. L’ancienne image est effacée.',
                DeplacerSite::FAIT => $qui.' a déplacé ce lieu dans une autre école.',
                DeplacerSite::ANNULE => $qui.' a annulé le déplacement.',
                FusionnerBrouillons::FAIT => $qui.' a réuni ces deux fiches : celle-ci reste.',
                FusionnerBrouillons::RANGEE => $qui.' a rangé cette fiche avec l’autre.',
                FusionnerBrouillons::ANNULE, FusionnerBrouillons::SORTIE => $qui.' a annulé la fusion.',
                ChangerPublication::RETIREE_SUR_DEMANDE => $qui.' a retiré la page, à la demande d’une personne vérifiée.',
                default => $qui.' a retiré la page.',
            },
            'etat' => match ($une['action']) {
                'ancienne' => MotsDEtat::mot('ancienne_retiree', false),
                'rouvrir' => 'Reprise en brouillon',
                DeplacerSite::FAIT => 'Lieu déplacé',
                DeplacerSite::ANNULE => 'Déplacement annulé',
                FusionnerBrouillons::FAIT => 'Fiches réunies',
                FusionnerBrouillons::RANGEE => 'Fiche rangée',
                FusionnerBrouillons::ANNULE => 'Fusion annulée',
                FusionnerBrouillons::SORTIE => 'Fiche ressortie',
                default => 'Page retirée',
            }];
    }

    /**
     * @param  Suivi  $item
     * @return array{quoi: string, detail: string, phrase: string, pourquoi: string, sansRaison: bool, etat: string, pastille: string}
     */
    private function suivi(object $item): array
    {
        return ['phrase' => self::enchainer(array_filter($item instanceof PublicationAgreement ? $this->accord($item) : $this->demande($item))),
            'pourquoi' => $this->pourquoi($item),
            // Annuler un accord avant la mise en ligne ne demande pas de raison : le dire vaut mieux que se taire.
            'sansRaison' => $this->publier && $item instanceof PublicationAgreement && $item->note() && $item->status === 'retire' && $item->published_at === null && blank($item->answer),
            'etat' => $item->etat(), 'pastille' => $item->pastille()] + match (true) {
                $item instanceof CampusSectionProposal => ['quoi' => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? 'Page', 'detail' => ContenuRubrique::detail($item)],
                $item instanceof ProgramProposal => ['quoi' => 'Formations', 'detail' => ElementFormation::resume($item)],
                $item instanceof PageProposal => ['quoi' => 'Horaires', 'detail' => PageProposal::libelle($item->shifts)],
                $item instanceof PublicationAgreement => ['quoi' => $item->section->titre(), 'detail' => implode(' · ', array_map($item->section->affichage(...), $item->lignes()))],
                default => ['quoi' => 'Mise en ligne de la page', 'detail' => $item->source_label.' ('.$item->scope_note.')'],
            };
    }

    /**
     * La même personne deux fois de suite ne se nomme qu'une fois : « Awa a noté l'accord, puis a publié. »
     *
     * @param  array<array-key, array{string, string}>  $gestes  qui, puis ce que cette personne a fait
     */
    private static function enchainer(array $gestes): string
    {
        $phrase = '';
        $avant = null;
        foreach ($gestes as [$qui, $fait]) {
            $phrase = $qui === $avant ? $phrase.', puis '.$fait : ltrim($phrase.'. '.$qui.' '.$fait, '. ');
            $avant = $qui;
        }

        return $phrase.'.';
    }

    /** @return list<array{string, string}|null> */
    private function accord(PublicationAgreement $item): array
    {
        $ecole = ! $item->note();

        return [
            [$this->qui($item->author_id, $ecole), $ecole ? 'a donné son accord' : 'a noté l’accord de l’école'],
            $item->confirmed_at === null ? null : ['L’école', 'a confirmé'],
            $item->published_by === null ? null : [$this->qui($item->published_by, false), 'a publié'],
            $item->closed_by === null ? null : match ($item->status) {
                // Seule l'école retire son accord sans raison à donner ; NTanova en écrit toujours une, sauf avant la publication.
                'retire' => [$this->qui($item->closed_by, $ecole && $item->answer === null), $item->published_at === null && ! $ecole ? 'a annulé l’accord' : 'a retiré l’accord'],
                'refuse' => [$this->qui($item->closed_by, false), 'a refusé'],
                default => null,
            },
        ];
    }

    /**
     * @param  CampusSectionProposal|ProgramProposal|PageProposal|CampusPublicationProposal  $item
     * @return list<array{string, string}|null>
     */
    private function demande(object $item): array
    {
        $suitEcole = ! $item instanceof PageProposal;
        $parEcole = ! $suitEcole || $item->parEcole();
        $assistee = $suitEcole && $item->assistee();
        $publie = $suitEcole ? $item->published_by : null;
        $auteur = $this->qui($item->author_id, $parEcole);
        if ($publie !== null && $publie === $item->author_id && ! $assistee) {
            return [[$auteur, match (true) {
                $item instanceof CampusPublicationProposal => 'a mis la page en ligne, sans deuxième personne',
                $item instanceof CampusSectionProposal && $item->public_request_id !== null => 'a retiré cette information, à la demande d’une personne vérifiée',
                $item->estRetrait() => 'a retiré cette information, sans deuxième personne',
                default => 'a publié ce changement, sans deuxième personne',
            }]];
        }

        return [
            [$auteur, match (true) {
                $item instanceof CampusPublicationProposal => 'a préparé la page',
                $item instanceof ProgramProposal && in_array($item->status, ['preparee', 'contactee', 'recue'], true) => 'a préparé une question pour l’école',
                $item instanceof CampusSectionProposal && $item->urgent => 'a masqué cette information tout de suite',
                $item->estRetrait() => 'a demandé le retrait',
                default => 'a proposé ce changement',
            }],
            $assistee && $item->confirmed_by !== null ? [$this->qui($item->confirmed_by, true), 'a confirmé'] : null,
            match (true) {
                $suitEcole && $item->accordRetire() !== null => [$this->qui($item->decided_by, true), 'a retiré son accord'],
                $item->status === 'refusee' => [$this->qui($item->decided_by, $assistee), 'a refusé'],
                $item->status === 'retiree' => [$this->qui($this->annulees[$item->id] ?? null, $parEcole), 'a annulé cette demande'],
                $item->status === 'sans_reponse' => ['L’école', 'n’a pas répondu en 30 jours'],
                $item->decided_by === null || $item->decided_by === $publie => null,
                default => [$this->qui($item->decided_by, false), 'a accepté'],
            },
            $publie === null ? null : [$this->qui($publie, false), $item->estRetrait() ? 'a confirmé le retrait' : 'a publié'],
        ];
    }

    /** @param Suivi $item */
    private function pourquoi(object $item): string
    {
        if ($item instanceof PublicationAgreement) {
            return $this->publier ? (string) $item->answer : '';
        }
        $refus = $item->status !== 'refusee' ? null : Arr::last($item->dialogue ?? [], fn (array $echange): bool => $echange['geste'] === 'refuser')['texte'] ?? null;

        return implode(' ', array_unique(array_filter([
            $this->relire && $item instanceof CampusSectionProposal ? $item->urgent_reason : null,
            $this->relire ? $refus : null,
            $this->motifs[$item->id] ?? null,
        ], filled(...))));
    }

    private function qui(?string $id, bool $ecole): string
    {
        $nom = $id === null ? null : ($this->noms[$id] ?? null);

        return $nom === null ? ($ecole ? 'L’école' : 'NTanova') : $nom.($ecole ? ' (école)' : ' (NTanova)');
    }

    /**
     * Une demande annulée ne garde pas elle-même qui l'a annulée : la trace le sait.
     *
     * @param  array<array-key, Suivi>  $suivis
     * @return array<string, string>
     */
    private function annulees(array $suivis): array
    {
        $ids = array_values(array_map(fn (object $item): string => $item->id, array_filter($suivis, fn (object $item): bool => $item->status === 'retiree')));

        return $ids === [] ? [] : Activity::query()->whereIn('subject_id', $ids)->whereIn('event', ['annuler', 'retirer'])->whereNotNull('causer_id')
            ->orderBy('id')->pluck('causer_id', 'subject_id')->map(fn (mixed $id): string => (string) $id)->all();
    }

    /**
     * Pourquoi une personne a publié seule : écrit avec la décision, et gardé en privé.
     *
     * @param  array<array-key, Suivi>  $suivis
     * @return array<string, string>
     */
    private function motifsDePublication(array $suivis): array
    {
        $seules = array_filter($suivis, fn (object $item): bool => ($item instanceof CampusSectionProposal || $item instanceof ProgramProposal) && $item->founder_exception && $item->published_at !== null);
        if ($seules === []) {
            return [];
        }
        $motifs = [];
        foreach (DB::table('publication_decisions')->whereIn('campus_id', array_unique(array_column($seules, 'campus_id')))->where('action', 'corriger_fondateur')
            ->whereIn('created_at', array_map(fn (object $item): string => (string) $item->getRawOriginal('published_at'), array_values($seules)))->get() as $ligne) {
            $trace = self::ouvrir($ligne->private_snapshot);
            $id = is_array($trace) ? $trace['section_proposal_id'] ?? $trace['program_proposal_id'] ?? null : null;
            if (is_string($id)) {
                $motifs[$id] = self::ouvrir($ligne->reason);
            }
        }

        return $motifs;
    }

    /** Une clé de chiffrement changée ne doit pas fermer l'historique. */
    private static function ouvrir(?string $secret): mixed
    {
        try {
            return $secret === null ? '' : decrypt($secret);
        } catch (DecryptException) {
            return '';
        }
    }
}
