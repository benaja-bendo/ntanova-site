<?php

namespace App\Actions\Dialogue;

use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolEnquiryMessage;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\AlerteDialogueEcole;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use JsonException;

final class TraiterQuestion
{
    /** Au-delà, une personne attend une réponse avant d'écrire encore à la même école. */
    public const MAX_SANS_REPONSE = 3;

    public function __construct(
        private DirectionJoignable $direction,
        private ResoudreContexteQuestion $contexte,
    ) {}

    /**
     * Un brouillon ouvert dans un autre onglet ne peut pas changer de compte, de destination,
     * de formation, de groupe ou de classe.
     *
     * @param  array<string,mixed>|null  $contexte
     */
    public function preparer(User $auteur, Campus $site, ?string $programId = null, ?array $contexte = null): string
    {
        $donnees = [
            'v' => 2,
            'auteur' => $auteur->id,
            'institution' => $site->institution_id,
            'campus' => $site->id,
            'cle' => (string) Str::uuid(),
            'kind' => $contexte['kind'] ?? ($programId ? 'formation' : 'site'),
            'program_id' => $contexte['program_id'] ?? $programId,
            'program_public_code' => $contexte['program_public_code'] ?? null,
            'group_code' => $contexte['group_code'] ?? null,
            'class_code' => $contexte['class_code'] ?? null,
            'snapshot' => $contexte['snapshot'] ?? null,
        ];

        return Crypt::encryptString(json_encode($donnees, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{
     *   cle:string,
     *   kind:string,
     *   program_id:?string,
     *   program_public_code:?string,
     *   group_code:?string,
     *   class_code:?string,
     *   snapshot:?array<string,mixed>
     * }
     */
    public function verifierEnvoi(User $auteur, Campus $site, string $envoi): array
    {
        try {
            $clair = Crypt::decryptString($envoi);
        } catch (DecryptException) {
            abort(409);
        }

        if (str_starts_with($clair, '{')) {
            try {
                $donnees = json_decode($clair, true, 10, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(409);
            }
            abort_unless(
                is_array($donnees)
                && ($donnees['v'] ?? null) === 2
                && ($donnees['auteur'] ?? null) === $auteur->id
                && ($donnees['institution'] ?? null) === $site->institution_id
                && ($donnees['campus'] ?? null) === $site->id
                && is_string($donnees['cle'] ?? null)
                && Str::isUuid($donnees['cle']),
                409
            );

            return [
                'cle' => $donnees['cle'],
                'kind' => is_string($donnees['kind'] ?? null) ? $donnees['kind'] : 'site',
                'program_id' => is_string($donnees['program_id'] ?? null) && Str::isUuid($donnees['program_id']) ? $donnees['program_id'] : null,
                'program_public_code' => is_string($donnees['program_public_code'] ?? null) ? $donnees['program_public_code'] : null,
                'group_code' => is_string($donnees['group_code'] ?? null) ? $donnees['group_code'] : null,
                'class_code' => is_string($donnees['class_code'] ?? null) ? $donnees['class_code'] : null,
                'snapshot' => is_array($donnees['snapshot'] ?? null) ? $donnees['snapshot'] : null,
            ];
        }

        // Compatibilité descendante avec les anciens jetons au format délimité par '|'
        $contexte = explode('|', $clair);
        $cle = array_pop($contexte);
        if (count($contexte) === 5) {
            $programId = array_pop($contexte);
            abort_unless($contexte === ['question', $auteur->id, $site->institution_id, $site->id] && Str::isUuid($cle), 409);
            abort_unless($programId === '' || Str::isUuid($programId), 409);

            return [
                'cle' => $cle,
                'kind' => $programId !== '' ? 'formation' : 'site',
                'program_id' => $programId !== '' ? $programId : null,
                'program_public_code' => null,
                'group_code' => null,
                'class_code' => null,
                'snapshot' => null,
            ];
        }

        abort_unless($contexte === ['question', $auteur->id, $site->institution_id, $site->id] && Str::isUuid($cle), 409);

        return [
            'cle' => $cle,
            'kind' => 'site',
            'program_id' => null,
            'program_public_code' => null,
            'group_code' => null,
            'class_code' => null,
            'snapshot' => null,
        ];
    }

    /** Ce formulaire a-t-il été ouvert par ce compte, pour ce site ? Un site retiré depuis compte encore. */
    public function estSonBrouillon(User $compte, string $numero, mixed $envoi): bool
    {
        if (! is_string($envoi)) {
            return false;
        }
        try {
            $clair = Crypt::decryptString($envoi);
        } catch (DecryptException) {
            return false;
        }
        $donnees = json_decode($clair, true);
        [$auteur, $site] = is_array($donnees)
            ? [$donnees['auteur'] ?? null, $donnees['campus'] ?? null]
            : [explode('|', $clair)[1] ?? null, explode('|', $clair)[3] ?? null];

        return $auteur === $compte->id && is_string($site)
            && Campus::query()->withTrashed()->where('public_number', $numero)->value('id') === $site;
    }

    /** Les questions de ce mois qui attendent encore : les clore ne libère pas de place. */
    public function sansReponse(User $auteur, string $campusId): int
    {
        return SchoolEnquiry::query()->parAuteur($auteur)->where('campus_id', $campusId)
            ->whereNull('answered_at')->where('consented_at', '>', now()->subDays(30))->count();
    }

    /**
     * Une parole depuis la conversation : elle prolonge la réponse de l'école sur le même motif, sinon elle pose une question.
     */
    public function ecrire(User $auteur, string $id, ?string $envoi, string $sujet, string $texte): SchoolEnquiry
    {
        abort_if($auteur->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        return DB::transaction(function () use ($auteur, $id, $envoi, $sujet, $texte): SchoolEnquiry {
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($auteur->id);
            $campus = SchoolEnquiry::query()->parAuteur($compte)->findOrFail($id)->campus_id;
            $fil = SchoolEnquiry::query()->parAuteur($compte)->where('campus_id', $campus)->with('messages')->get()
                ->sortByDesc(fn (SchoolEnquiry $q) => $q->dateDernierMessage()->getTimestamp());

            // Deux appuis sur « Envoyer » : le même texte, à l'instant, ne part qu'une fois.
            $deja = $fil->first(function (SchoolEnquiry $q) use ($texte): bool {
                $suite = $q->messages->where('sender_side', 'visiteur')->last();
                [$corps, $date] = $suite ? [$suite->body, $suite->created_at] : [$q->question, $q->consented_at];

                return $corps === $texte && $date->gt(now()->subMinutes(2));
            });
            if ($deja) {
                return $deja;
            }

            $cible = $fil->first(fn (SchoolEnquiry $q) => $q->topic === $sujet && $q->peutSuivreVisiteur());
            if ($cible) {
                $this->suivreVisiteur($compte, $cible->id, $texte);

                return $cible;
            }

            abort_if($envoi === null, 409);
            $numero = Campus::query()->publiques()->findOrFail($campus)->public_number;

            return $this->envoyer($compte, (string) $numero, $envoi, $sujet, $texte);
        }, 3);
    }

    public function envoyer(User $auteur, string $numero, string $envoi, string $sujet, string $question): SchoolEnquiry
    {
        abort_if($auteur->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        return DB::transaction(function () use ($auteur, $numero, $envoi, $sujet, $question): SchoolEnquiry {
            // Le verrou du compte sérialise deux envois du même formulaire après une coupure.
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($auteur->id);
            abort_if($compte->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

            $site = Campus::query()->publiques()->with('institution:id,name')
                ->where('public_number', $numero)->sharedLock()->firstOrFail();
            $jeton = $this->verifierEnvoi($compte, $site, $envoi);
            $this->direction->garantir($site, $compte);

            $precedent = SchoolEnquiry::query()->parAuteur($compte)->where('request_id', $jeton['cle'])->first();
            if ($precedent) {
                abort_unless($precedent->campus_id === $site->id && $precedent->topic === $sujet
                    && $precedent->question === $question && $precedent->withdrawn_at === null, 409);

                return $precedent;
            }

            abort_if($this->sansReponse($compte, $site->id) >= self::MAX_SANS_REPONSE, 429,
                self::MAX_SANS_REPONSE.' questions attendent déjà une réponse de cette école. Rien n’a été envoyé.');

            // Revérification stricte du contexte au moment de l'envoi : aucun basculement silencieux si le groupe ou la formation a changé ou disparu.
            $formationRef = $jeton['program_public_code'] ?? $jeton['program_id'];
            $verifie = $this->contexte->resoudre($site, $formationRef, $jeton['group_code'], $jeton['class_code'], 409);

            if ($jeton['kind'] === 'groupe' && is_array($jeton['snapshot']) && is_array($verifie['snapshot'])) {
                $change = ($jeton['snapshot']['horaire'] ?? null) !== ($verifie['snapshot']['horaire'] ?? null)
                    || ($jeton['snapshot']['statut'] ?? null) !== ($verifie['snapshot']['statut'] ?? null)
                    || ($jeton['snapshot']['groupe'] ?? null) !== ($verifie['snapshot']['groupe'] ?? null);
                abort_if($change, 409, 'Les informations de ce groupe ont changé depuis l’ouverture du formulaire. Vérifiez la page avant d’envoyer.');
            }

            $message = new SchoolEnquiry;
            $message->forceFill([
                'user_id' => $compte->id,
                'request_id' => $jeton['cle'],
                'institution_id' => $site->institution_id,
                'campus_id' => $site->id,
                'program_id' => $verifie['program_id'],
                'destination' => SchoolEnquiry::destination($site),
                'context_label' => $verifie['label'],
                'context_kind' => $verifie['kind'],
                'program_public_code' => $verifie['program_public_code'],
                'group_code' => $verifie['group_code'],
                'class_code' => $verifie['class_code'],
                'context_snapshot' => $verifie['snapshot'],
                'consented_at' => now(),
                'topic' => $sujet,
                'question' => $question,
            ])->save();

            $destinataires = $this->direction->destinatairesActifs($site, $compte);
            if ($destinataires->isNotEmpty()) {
                Notification::send($destinataires, new AlerteDialogueEcole(
                    $message->id,
                    'ecole',
                    $site->institution->name,
                    SchoolEnquiry::SUJETS[$sujet] ?? 'Question',
                ));
            }

            return $message;
        }, 3);
    }

    public function repondre(User $responsable, string $mandat, string $id, string $reponse): void
    {
        DB::transaction(function () use ($responsable, $mandat, $id, $reponse): void {
            $actif = SchoolMembership::query()->disponibles($responsable)
                ->autorise($responsable, PermissionEcole::RepondreQuestions)->sharedLock()->findOrFail($mandat);
            $message = SchoolEnquiry::query()->pourDirection($actif)->lockForUpdate()->findOrFail($id);
            abort_if($message->estClos(), 409);
            $site = Campus::query()->ouvert()->with('institution:id,name')->sharedLock()->findOrFail($message->campus_id);

            $maintenant = now();
            if ($message->answered_at === null) {
                $message->answer = $reponse;
                $message->answer_membership_id = $actif->id;
                $message->answered_at = $maintenant;
                $message->school_read_at = $maintenant;
                $message->save();
            } elseif ($message->nombreSuivis() === 0 && $message->answer_membership_id === $actif->id && $message->answer === $reponse) {
                return;
            } elseif ($message->peutRepondreEcole()) {
                $suivi = new SchoolEnquiryMessage;
                $suivi->forceFill([
                    'enquiry_id' => $message->id,
                    'sender_side' => 'ecole',
                    'sender_user_id' => $responsable->id,
                    'membership_id' => $actif->id,
                    'body' => $reponse,
                    'created_at' => $maintenant,
                ])->save();
                $message->school_read_at = $maintenant;
                $message->save();
                $message->touch();
            } else {
                abort(409);
            }

            $auteur = User::query()->whereNotNull('email_verified_at')->find($message->user_id);
            if ($auteur) {
                $auteur->notify(new AlerteDialogueEcole(
                    $message->id,
                    'visiteur',
                    $site->institution->name,
                    SchoolEnquiry::SUJETS[$message->topic] ?? 'Question',
                ));
            }
        }, 3);
    }

    public function suivreVisiteur(User $auteur, string $id, string $precision): void
    {
        abort_if($auteur->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        DB::transaction(function () use ($auteur, $id, $precision): void {
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($auteur->id);
            abort_if($compte->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

            $message = SchoolEnquiry::query()->parAuteur($compte)->lockForUpdate()->findOrFail($id);
            abort_unless($message->peutSuivreVisiteur(), 409);

            $site = Campus::query()->ouvert()->with('institution:id,name')->sharedLock()->findOrFail($message->campus_id);
            $destinataires = $this->direction->destinatairesActifs($site, $compte, false);
            abort_if($destinataires->isEmpty(), 404);

            $maintenant = now();
            $suivi = new SchoolEnquiryMessage;
            $suivi->forceFill([
                'enquiry_id' => $message->id,
                'sender_side' => 'visiteur',
                'sender_user_id' => $compte->id,
                'membership_id' => null,
                'body' => $precision,
                'created_at' => $maintenant,
            ])->save();
            $message->visitor_read_at = $maintenant;
            $message->save();
            $message->touch();

            Notification::send($destinataires, new AlerteDialogueEcole(
                $message->id,
                'ecole',
                $site->institution->name,
                SchoolEnquiry::SUJETS[$message->topic] ?? 'Question',
            ));
        }, 3);
    }

    public function clore(User $acteur, string $id, ?string $mandatId = null): void
    {
        DB::transaction(function () use ($acteur, $id, $mandatId): void {
            if ($mandatId !== null) {
                $actif = SchoolMembership::query()->disponibles($acteur)
                    ->autorise($acteur, PermissionEcole::RepondreQuestions)->sharedLock()->findOrFail($mandatId);
                $message = SchoolEnquiry::query()->pourDirection($actif)->lockForUpdate()->findOrFail($id);
            } else {
                $message = SchoolEnquiry::query()->parAuteur($acteur)->lockForUpdate()->findOrFail($id);
            }

            // Des deux côtés, on clôt la conversation : toutes les questions de cette personne sur ce lieu.
            $aClore = (isset($actif) ? SchoolEnquiry::query()->pourDirection($actif)->where('user_id', $message->user_id)
                : SchoolEnquiry::query()->parAuteur($acteur))
                ->where('campus_id', $message->campus_id)->lockForUpdate()->get();
            foreach ($aClore->whereNull('closed_at') as $question) {
                $question->closed_at = now();
                $question->closed_by = $acteur->id;
                $question->save();
            }
        }, 3);
    }

    public function signalerAbus(User $responsable, string $mandatId, string $id, string $motif): void
    {
        DB::transaction(function () use ($responsable, $mandatId, $id, $motif): void {
            $actif = SchoolMembership::query()->disponibles($responsable)
                ->autorise($responsable, PermissionEcole::RepondreQuestions)->sharedLock()->findOrFail($mandatId);
            $message = SchoolEnquiry::query()->pourDirection($actif)->lockForUpdate()->findOrFail($id);

            if ($message->abuse_reported_at === null) {
                $instant = now();
                $message->abuse_reported_at = $instant;
                $message->abuse_reason = mb_substr(trim($motif), 0, 240);
                $message->abuse_reported_by = $responsable->id;
                $message->closed_at ??= $instant;
                $message->closed_by ??= $responsable->id;
                $message->save();
                $this->clore($responsable, $message->id, $actif->id);

                activity('dialogue')->causedBy($responsable)->performedOn($message)->event('abus_signale')
                    ->withProperties(['campus_id' => $message->campus_id, 'auteur_id' => $message->user_id])
                    ->log('Échange signalé pour abus par l’établissement');
            }
        }, 3);
    }

    public function retirer(User $auteur, string $id): void
    {
        DB::transaction(function () use ($auteur, $id): void {
            $message = SchoolEnquiry::query()->parAuteur($auteur)->lockForUpdate()->findOrFail($id);
            if (! $message->withdrawn_at) {
                $message->withdrawn_at = now();
                $message->save();
            }
        }, 3);
    }
}
