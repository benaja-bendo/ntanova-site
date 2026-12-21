<?php

namespace App\Actions\Dialogue;

use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusProgram;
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

final class TraiterQuestion
{
    public function __construct(private DirectionJoignable $direction) {}

    /** Un brouillon ouvert dans un autre onglet ne peut pas changer de compte, de destination ou de formation. */
    public function preparer(User $auteur, Campus $site, ?string $programId = null): string
    {
        return Crypt::encryptString(implode('|', ['question', $auteur->id, $site->institution_id, $site->id, $programId ?? '', Str::uuid()]));
    }

    /** @return array{cle:string,program_id:?string} */
    public function verifierEnvoi(User $auteur, Campus $site, string $envoi): array
    {
        try {
            $contexte = explode('|', Crypt::decryptString($envoi));
        } catch (DecryptException) {
            abort(409);
        }

        $cle = array_pop($contexte);
        if (count($contexte) === 5) {
            $programId = array_pop($contexte);
            abort_unless($contexte === ['question', $auteur->id, $site->institution_id, $site->id] && Str::isUuid($cle), 409);
            abort_unless($programId === '' || Str::isUuid($programId), 409);

            return ['cle' => $cle, 'program_id' => $programId !== '' ? $programId : null];
        }

        abort_unless($contexte === ['question', $auteur->id, $site->institution_id, $site->id] && Str::isUuid($cle), 409);

        return ['cle' => $cle, 'program_id' => null];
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

            $programme = $jeton['program_id']
                ? CampusProgram::query()->actifs()->where('campus_id', $site->id)->find($jeton['program_id'])
                : null;

            $message = new SchoolEnquiry;
            $message->forceFill([
                'user_id' => $compte->id, 'request_id' => $jeton['cle'], 'institution_id' => $site->institution_id,
                'campus_id' => $site->id, 'program_id' => $programme?->id,
                'destination' => SchoolEnquiry::destination($site),
                'context_label' => $programme ? mb_substr($programme->title, 0, 160) : null,
                'consented_at' => now(), 'topic' => $sujet, 'question' => $question,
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

            if ($message->answered_at === null) {
                $message->answer = $reponse;
                $message->answer_membership_id = $actif->id;
                $message->answered_at = now();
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
                    'created_at' => now(),
                ])->save();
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

            $suivi = new SchoolEnquiryMessage;
            $suivi->forceFill([
                'enquiry_id' => $message->id,
                'sender_side' => 'visiteur',
                'sender_user_id' => $compte->id,
                'membership_id' => null,
                'body' => $precision,
                'created_at' => now(),
            ])->save();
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

            if ($message->closed_at === null) {
                $message->closed_at = now();
                $message->closed_by = $acteur->id;
                $message->save();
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
