<?php

namespace App\Actions\Messages;

use App\Enums\Role;
use App\Models\Campus;
use App\Models\PublicRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class Traiter
{
    public const ETATS = [
        'recue' => 'Reçu', 'ouverte' => 'Ouvert', 'en_attente' => 'En attente', 'close' => 'Clos', 'indesirable' => 'Indésirable',
    ];

    public const DECISIONS = [
        'contact' => ['traitee' => 'Demande traitée', 'indesirable' => 'Indésirable'],
        'absente' => ['existe' => 'École retrouvée', 'deja_presente' => 'Déjà présente', 'introuvable' => 'Introuvable', 'non_retenue' => 'Non retenue'],
        'erreur' => ['retenue' => 'Correction retenue', 'fiche_juste' => 'Fiche déjà juste', 'non_retenue' => 'Non retenue'],
        'retrait' => [],
    ];

    public const REORIENTATIONS = ['contact' => ['absente', 'erreur', 'retrait'], 'retrait' => ['erreur']];

    public const LIBELLES = [
        'impossible_a_verifier' => 'Impossible à vérifier', 'retiree' => 'Retrait constaté', 'reorientee' => 'Réorientée',
        'a_l_annuaire' => 'Transmise à l’annuaire', 'au_retrait' => 'Transmise aux retraits',
    ];

    public function __construct(private Retirer $retirer) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $auteur, string $reference, int $version, string $geste, array $champs): PublicRequest
    {
        abort_unless($auteur->hasRole(Role::Administrateur), 403);

        return DB::transaction(function () use ($auteur, $reference, $version, $geste, $champs) {
            $message = PublicRequest::query()->lockForUpdate()->findOrFail($reference);
            abort_unless($message->row_version === $version, 409, 'Cette demande a changé entre-temps. Rien n’a été écrasé.');
            $suivi = $message->handling;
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
                    $suivi['removal'] = $this->retirer->rouvrir($suivi['removal'] ?? []);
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
                        if ($message->kind === 'contact' || isset($suivi['removal']['targets'])) {
                            throw new DomainException('La demande ne permet pas de modifier ce rattachement.');
                        }
                        $numero = $champs['numero'] ?? null;
                        $site = $numero ? Campus::withTrashed()->where('public_number', $numero)->first() : null;
                        if ($numero && ! $site) {
                            throw new DomainException('Aucune fiche ne porte ce numéro.');
                        }
                        $message->campus_id = $site?->id;
                        break;
                    case 'retrouver':
                        // Le site vient du serveur : l'écran de création, ou la fiche désignée par l'agent.
                        if ($message->kind !== 'absente' || isset(self::LIBELLES[$message->decision]) || empty($champs['site'])) {
                            throw new DomainException('Cette demande ne mène pas à une école.');
                        }
                        $message->campus_id = $champs['site'];
                        $message->decision = $champs['decision'];
                        $suivi['decision_note'] = null;
                        if ($message->reply_state !== 'a_faire') {
                            $message->closed_at = now();
                            $message->state = 'close';
                        }
                        break;
                    case 'decider':
                        $decision = $champs['decision'] ?? '';
                        $note = $champs['note'] ?? null;
                        if (! isset(self::DECISIONS[$message->kind][$decision]) || isset(self::LIBELLES[$message->decision])) {
                            throw new DomainException('Choisis une décision compatible avec cette demande.');
                        }
                        if ($note && ! in_array($decision, ['non_retenue', 'introuvable'], true)) {
                            throw new DomainException('Une note accompagne uniquement un refus ou une école introuvable.');
                        }
                        $message->decision = $decision;
                        $suivi['decision_note'] = $note;
                        if ($decision === 'indesirable') {
                            $message->spam_since = now();
                            $message->state = 'indesirable';
                            $message->notice_due_at = null;
                        }
                        break;
                    case 'reorienter':
                        $suite = $this->reorienter($message, $champs['vers'] ?? '');
                        $suivi['redirected_to'] = $suite->id;
                        if ($message->kind === 'retrait') {
                            $suivi['removal'] = ['outcome' => 'reorientee', 'checked_at' => now()->toIso8601String()];
                        }
                        break;
                    case 'repondre':
                    case 'impossible':
                        $this->noterReponse($message, $geste, $champs['jour'] ?? null);
                        break;
                    case 'clore':
                        if (! $message->decision || $message->reply_state === 'a_faire') {
                            throw new DomainException('Prends une décision et règle la réponse demandée avant de clore.');
                        }
                        if ($message->decision === 'retiree') {
                            $this->retirer->verifierAbsence($suivi['removal']);
                        }
                        $message->closed_at = now();
                        $message->state = 'close';
                        break;
                    default:
                        $suivi['removal'] = $this->retirer->handle($message, $geste, $champs, $auteur);
                }
            } else {
                throw new DomainException('Ce geste n’est plus disponible pour cette demande.');
            }

            if ($message->decision !== $avant) {
                $suivi['decided_at'] = $message->decision ? now()->toIso8601String() : null;
            }
            $suivi['events'][] = ['what' => $geste, 'at' => now()->toIso8601String(), 'by_user' => $auteur->id];
            $message->handling = $suivi;
            $message->row_version++;
            $message->save();

            return $suite ?? $message;
        }, 3);
    }

    private function noterReponse(PublicRequest $message, string $geste, ?string $jour): void
    {
        if (! $message->decision || $message->reply_state !== 'a_faire') {
            throw new DomainException('Il faut une décision et une réponse demandée.');
        }
        if ($geste === 'impossible') {
            $message->reply_state = 'impossible';

            return;
        }
        if (! $jour || $jour < $message->received_at->timezone('Africa/Brazzaville')->toDateString() || $jour > now('Africa/Brazzaville')->toDateString()) {
            throw new DomainException('Choisis un jour compris entre la réception et aujourd’hui.');
        }
        $message->reply_state = 'faite';
        $message->replied_on = Carbon::parse($jour);
    }

    private function reorienter(PublicRequest $message, string $vers): PublicRequest
    {
        if ($message->decision || ! in_array($vers, self::REORIENTATIONS[$message->kind] ?? [], true)
            || isset($message->handling['removal']['outcome']) || ($vers === 'retrait' && $message->reply_channel === 'non')) {
            throw new DomainException('Cette réorientation est impossible. Un retrait nécessite un moyen de réponse.');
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
