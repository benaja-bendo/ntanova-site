<?php

namespace App\Actions\Messages;

use App\Actions\Ecoles\FusionnerBrouillons;
use App\Models\Campus;
use App\Models\PublicRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class Traiter
{
    public const ETATS = [
        'recue' => 'À lire', 'ouverte' => 'Ouvert', 'en_attente' => 'En attente', 'close' => 'Classé', 'indesirable' => 'Indésirable',
    ];

    public const DECISIONS = [
        'contact' => ['traitee' => 'C’est réglé', 'indesirable' => 'Indésirable'],
        'absente' => ['existe' => 'École ajoutée', 'deja_presente' => 'École déjà sur le site', 'introuvable' => 'École introuvable', 'non_retenue' => 'Pas retenu'],
        'erreur' => ['retenue' => 'La page est corrigée', 'fiche_juste' => 'La page était déjà juste', 'non_retenue' => 'Pas retenu'],
        'retrait' => [],
    ];

    /** Un refus se comprend mieux plus tard avec sa raison. */
    public const AVEC_NOTE = ['non_retenue', 'introuvable'];

    public const REORIENTATIONS = ['contact' => ['absente', 'erreur', 'retrait'], 'retrait' => ['erreur']];

    public const LIBELLES = [
        'impossible_a_verifier' => 'Impossible de vérifier qui demande', 'retiree' => 'Retrait fait', 'reorientee' => 'Traité dans un autre message',
        'a_l_annuaire' => 'Traité dans un autre message', 'au_retrait' => 'Traité comme un retrait',
    ];

    public const REPONSES = ['non_demandee' => 'Aucune réponse demandée', 'a_faire' => 'Réponse attendue', 'faite' => 'Réponse donnée', 'impossible' => 'Personne impossible à joindre'];

    /** Ce que chaque geste vient de faire. Ouvrir un message n'enregistre rien que la personne ait décidé : l'écran ne dit rien. */
    private const FAITS = [
        'restaurer' => 'Ce message n’est plus indésirable.', 'rouvrir' => 'Message rouvert.', 'reprendre' => 'Tu as repris ce message.',
        'attendre' => 'Mis en attente. Ce message reste dans la liste, après les autres.', 'relancer' => 'L’alerte par e-mail va repartir.',
        'reorienter' => 'Un nouveau message est ouvert, avec le même contenu. Continue ici.', 'classer' => 'C’est classé.',
        'verifier' => 'Vérifié. Il reste à retirer l’information.', 'verification_impossible' => 'C’est noté. Rien n’est retiré de la page.',
        'autre_chose' => 'Choisis ce qu’il faut encore retirer. La personne est déjà vérifiée.',
    ];

    public function __construct(private Retirer $retirer, private AvancerRetrait $avancer) {}

    /** Une fois la décision prise, ce qui reste avant de classer : la liste, « À traiter » et le dossier disent le même mot. */
    public static function reste(PublicRequest $message): ?string
    {
        return $message->decision === null || $message->state !== 'ouverte' ? null : ($message->reply_state === 'a_faire' ? 'À répondre' : 'À classer');
    }

    public static function dit(string $geste, PublicRequest $message, ?string $quoi = null): ?string
    {
        if ($geste === 'rattacher') {
            return $message->campus_id ? 'École enregistrée.' : 'Ce message n’est plus lié à une école.';
        }
        if (! in_array($geste, ['retirer', 'fait'], true)) {
            return self::FAITS[$geste] ?? null;
        }
        $suite = $message->reply_state === 'a_faire' ? ' Il reste à répondre à la personne.' : ' Il reste à classer ce message.';
        // Rien n'est parti par un bouton : c'est la personne qui l'a lu, pas l'écran qui le sait.
        if ($geste === 'fait') {
            return 'C’est noté : tu as relu la page, et l’information n’y est plus.'.$suite;
        }
        $vu = match ($quoi) {
            'telephone' => 'les familles ne voient plus ce numéro', 'photos' => 'les familles ne voient plus cette photo',
            'mot_direction' => 'les familles ne voient plus le mot de la direction', default => 'les familles ne trouvent plus cette page',
        };

        return match (true) {
            $message->decision === 'retiree' => "C’est retiré : {$vu}.".$suite,
            app(AvancerRetrait::class)->enAttente($message) !== null => 'C’est caché : '.$vu.'. Une autre personne doit confirmer ce retrait.',
            default => "C’est retiré : {$vu}. Relis la page avant de continuer.",
        };
    }

    /** @param array<string,mixed> $champs */
    public function handle(User $auteur, string $reference, int $version, string $geste, array $champs): PublicRequest
    {
        abort_unless($auteur->traiteLesMessages(), 403);

        return DB::transaction(function () use ($auteur, $reference, $version, $geste, $champs) {
            $message = PublicRequest::query()->lockForUpdate()->findOrFail($reference);
            abort_unless($message->row_version === $version, 409, 'Ce message a changé entre-temps. Rien n’a été écrasé.');
            $suite = null;
            $avant = $message->decision;

            if ($geste === 'ouvrir' && ! $message->opened_at) {
                $message->opened_at = now();
                if ($message->state === 'recue') {
                    $message->state = 'ouverte';
                }
            } elseif ($geste === 'restaurer' && $message->state === 'indesirable') {
                $message->state = $message->opened_at ? 'ouverte' : 'recue';
                $message->spam_since = $message->decision = null;
                if (! $message->notified_at) {
                    $message->notice_due_at = now();
                }
            } elseif ($geste === 'rouvrir' && $message->state === 'close') {
                $message->closed_at = null;
                $message->state = 'ouverte';
                if ($message->kind === 'retrait') {
                    $this->noter($message, ['removal' => $this->retirer->rouvrir($message->handling['removal'] ?? [])]);
                    $message->decision = $message->replied_on = null;
                    $message->reply_state = 'a_faire';
                }
            } elseif ($geste === 'reprendre' && $message->state === 'en_attente') {
                $message->state = 'ouverte';
            } elseif ($geste === 'relancer' && $message->notice_error && ! $message->notified_at && ! in_array($message->state, ['indesirable', 'close'], true)) {
                $message->notice_due_at = now();
                $message->notice_attempts = 0;
                $message->notice_first_at = $message->notice_error = $message->notice_lease = null;
            } elseif ($message->state === 'ouverte' && $message->opened_at) {
                switch ($geste) {
                    case 'attendre':
                        $message->state = 'en_attente';
                        break;
                    case 'rattacher':
                        $this->rattacher($message, $champs['numero'] ?? null);
                        break;
                    case 'retrouver':
                        // Le site vient du serveur : l'écran de création, ou la fiche désignée par l'agent.
                        if ($message->kind !== 'absente' || isset(self::LIBELLES[$message->decision]) || empty($champs['site'])) {
                            throw new DomainException('Ce message ne mène pas à une école.');
                        }
                        $message->campus_id = $champs['site'];
                        $message->decision = $champs['decision'];
                        $this->noter($message, ['decision_note' => null]);
                        if ($message->reply_state !== 'a_faire') {
                            $message->closed_at = now();
                            $message->state = 'close';
                        }
                        break;
                    case 'reorienter':
                        $suite = $this->reorienter($message, $champs['vers'] ?? '');
                        $this->noter($message, ['redirected_to' => $suite->id]
                            + ($message->kind === 'retrait' ? ['removal' => ['outcome' => 'reorientee', 'checked_at' => now()->toIso8601String()]] : []));
                        break;
                    case 'classer':
                        $this->classer($message, $champs);
                        break;
                    default:
                        $this->retirer->handle($message, $geste, $champs, $auteur);
                        if ($geste === 'verifier') {
                            $this->noter($message, ['removal' => ['checked_by' => $auteur->id] + $message->handling['removal']]);
                        }
                }
            } else {
                throw new DomainException('Ce geste n’est plus possible pour ce message.');
            }

            if ($message->decision !== $avant) {
                $this->noter($message, ['decided_at' => $message->decision ? now()->toIso8601String() : null]);
            }
            $this->noter($message, ['events' => [...($message->handling['events'] ?? []), ['what' => $geste, 'at' => now()->toIso8601String(), 'by_user' => $auteur->id]]]);
            $message->row_version++;
            $message->save();

            return $suite ?? $message;
        }, 3);
    }

    /** @param array<string,mixed> $suivi */
    private function noter(PublicRequest $message, array $suivi): void
    {
        $message->handling = $suivi + $message->handling;
    }

    private function rattacher(PublicRequest $message, ?string $numero): void
    {
        if ($message->kind === 'contact' || $this->avancer->enAttente($message) !== null || $this->avancer->faits($message)->isNotEmpty()) {
            throw new DomainException('L’école de ce message ne change plus : un retrait a déjà été fait pour elle.');
        }
        $site = $numero ? Campus::withTrashed()->where('public_number', $numero)->first() : null;
        if ($numero && ! $site) {
            throw new DomainException('Aucune école ne porte ce numéro.');
        }
        // Le numéro d'une fiche rangée avec une autre désigne celle qui reste.
        $message->campus_id = $site?->trashed() ? FusionnerBrouillons::suite($site->id) ?? $site->id : $site?->id;
    }

    /**
     * La décision, la réponse et le classement en un seul envoi : tout passe, ou rien.
     *
     * @param  array<string,mixed>  $champs
     */
    private function classer(PublicRequest $message, array $champs): void
    {
        // Un retrait, une école ajoutée ou un message transmis ont déjà leur décision.
        if (! isset(self::LIBELLES[$message->decision])) {
            $decision = $champs['decision'] ?? $message->decision ?? ($message->kind === 'contact' ? 'traitee' : '');
            if (! isset(self::DECISIONS[$message->kind][$decision])) {
                throw new DomainException($message->kind === 'retrait' ? 'Termine d’abord le retrait, ou dis pourquoi il ne se fait pas.' : 'Dis d’abord ce que tu as décidé.');
            }
            $note = in_array($decision, self::AVEC_NOTE, true) ? $champs['note'] ?? $message->handling['decision_note'] ?? null : null;
            $message->decision = $decision;
            $this->noter($message, ['decision_note' => $note]);
            if ($decision === 'indesirable') {
                $message->spam_since = now();
                $message->state = 'indesirable';
                $message->notice_due_at = null;

                return;
            }
        }
        if ($message->decision === 'retiree' && $this->avancer->revenu($message)) {
            throw new DomainException('L’information retirée se voit de nouveau sur la page. Regarde la page de l’école avant de classer.');
        }
        if ($message->reply_state === 'a_faire') {
            $this->noterReponse($message, $champs['reponse'] ?? '', $champs['jour'] ?? null);
        }
        $message->closed_at = now();
        $message->state = 'close';
    }

    private function noterReponse(PublicRequest $message, string $reponse, ?string $jour): void
    {
        if (! in_array($reponse, ['faite', 'impossible'], true)) {
            throw new DomainException('Dis d’abord si tu as répondu à cette personne.');
        }
        $message->reply_state = $reponse;
        if ($reponse === 'impossible') {
            return;
        }
        $aujourdhui = now('Africa/Brazzaville')->toDateString();
        $jour ??= $aujourdhui;
        if ($jour < $message->received_at->timezone('Africa/Brazzaville')->toDateString() || $jour > $aujourdhui) {
            throw new DomainException('Le jour de ta réponse se trouve entre l’arrivée du message et aujourd’hui.');
        }
        $message->replied_on = Carbon::parse($jour);
    }

    private function reorienter(PublicRequest $message, string $vers): PublicRequest
    {
        if ($message->decision || ! in_array($vers, self::REORIENTATIONS[$message->kind] ?? [], true)
            || isset($message->handling['removal']['outcome']) || ($vers === 'retrait' && $message->reply_channel === 'non')) {
            throw new DomainException('Ce message ne peut pas passer dans cette liste. Un retrait demande de pouvoir joindre la personne.');
        }
        $suite = new PublicRequest;
        $suite->forceFill([
            'id' => PublicRequest::reference($vers), 'kind' => $vers, 'received_at' => now(), 'opened_at' => now(), 'state' => 'ouverte',
            'reply_channel' => $message->reply_channel, 'reply_state' => $message->reply_state, 'campus_id' => $message->campus_id,
            'versions' => [1 => ['content' => $message->contenu(), 'received_at' => now()->toIso8601String(), 'late' => false]],
            'handling' => ['redirected_from' => $message->id, 'events' => [['what' => 'reorientee', 'at' => now()->toIso8601String()]]],
        ])->save();
        $message->decision = $message->kind === 'retrait' ? 'reorientee' : ($vers === 'retrait' ? 'au_retrait' : 'a_l_annuaire');

        return $suite;
    }
}
