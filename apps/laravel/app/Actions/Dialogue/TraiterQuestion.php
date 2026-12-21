<?php

namespace App\Actions\Dialogue;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TraiterQuestion
{
    public function __construct(private DirectionJoignable $direction) {}

    /** Un brouillon ouvert dans un autre onglet ne peut pas changer de compte ou de destination. */
    public function preparer(User $auteur, Campus $site): string
    {
        return Crypt::encryptString(implode('|', ['question', $auteur->id, $site->institution_id, $site->id, Str::uuid()]));
    }

    public function verifierEnvoi(User $auteur, Campus $site, string $envoi): string
    {
        try {
            $contexte = explode('|', Crypt::decryptString($envoi));
        } catch (DecryptException) {
            abort(409);
        }

        $cle = array_pop($contexte);
        abort_unless($contexte === ['question', $auteur->id, $site->institution_id, $site->id] && Str::isUuid($cle), 409);

        return $cle;
    }

    public function envoyer(User $auteur, string $numero, string $envoi, string $sujet, string $question): SchoolEnquiry
    {
        return DB::transaction(function () use ($auteur, $numero, $envoi, $sujet, $question): SchoolEnquiry {
            // Le verrou du compte sérialise deux envois du même formulaire après une coupure.
            User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($auteur->id);
            $site = Campus::query()->publiques()->with('institution:id,name')
                ->where('public_number', $numero)->sharedLock()->firstOrFail();
            $cle = $this->verifierEnvoi($auteur, $site, $envoi);
            $this->direction->garantir($site, $auteur);

            $precedent = SchoolEnquiry::query()->parAuteur($auteur)->where('request_id', $cle)->first();
            if ($precedent) {
                abort_unless($precedent->campus_id === $site->id && $precedent->topic === $sujet
                    && $precedent->question === $question && $precedent->withdrawn_at === null, 409);

                return $precedent;
            }

            $message = new SchoolEnquiry;
            $message->forceFill([
                'user_id' => $auteur->id, 'request_id' => $cle, 'institution_id' => $site->institution_id,
                'campus_id' => $site->id, 'destination' => SchoolEnquiry::destination($site),
                'consented_at' => now(), 'topic' => $sujet, 'question' => $question,
            ])->save();

            return $message;
        }, 3);
    }

    public function repondre(User $responsable, string $mandat, string $id, string $reponse): void
    {
        DB::transaction(function () use ($responsable, $mandat, $id, $reponse): void {
            $actif = SchoolMembership::query()->disponibles($responsable)
                ->where('role', RoleEcole::Directeur)->sharedLock()->findOrFail($mandat);
            $message = SchoolEnquiry::query()->pourDirection($actif)->lockForUpdate()->findOrFail($id);
            Campus::query()->ouvert()->sharedLock()->findOrFail($message->campus_id);
            if ($message->answered_at !== null) {
                abort_unless($message->answer_membership_id === $actif->id && $message->answer === $reponse, 409);

                return;
            }

            $message->answer = $reponse;
            $message->answer_membership_id = $actif->id;
            $message->answered_at = now();
            $message->save();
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
