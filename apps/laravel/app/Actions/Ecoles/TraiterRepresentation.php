<?php

namespace App\Actions\Ecoles;

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\ReponseRepresentation;
use App\Support\DatesScolaires;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TraiterRepresentation
{
    public function __construct(private InviterDansUneEcole $inviter) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, string $id, array $champs, bool $interne, bool $essai = false): void
    {
        DB::transaction(function () use ($acteur, $id, $champs, $interne, $essai): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            $item = RepresentationRequest::query()->lockForUpdate()->findOrFail($id);
            if ($interne) {
                abort_unless($acteur->peutEnInterne('acces') && $item->user_id !== $acteur->id, 403);
            } else {
                abort_unless($item->user_id === $acteur->id, 404);
            }
            abort_unless(in_array($item->status, RepresentationRequest::OUVERTES, true) && $item->revision === (int) $champs['revision'], 409);
            $geste = $champs['geste'];
            $suivant = match (true) {
                ! $interne && $geste === 'retirer' => 'retiree',
                ! $interne && $geste === 'repondre' && $item->status === 'precision' => 'envoyee',
                $interne && $geste === 'preciser' && $item->status === 'envoyee' => 'precision',
                $interne && $geste === 'refuser' => 'refusee',
                $interne && $geste === 'inviter' && $item->status === 'envoyee' => 'acceptee',
                default => abort(409),
            };
            if ($suivant === 'acceptee') {
                $this->verifier($acteur, $item, $champs, $essai);
            }
            if (in_array($suivant, ['acceptee', 'refusee'], true)) {
                $item->decided_by = $acteur->id;
                $item->decided_at = now();
            }
            if (isset($champs['message'])) {
                $item->dialogue = [...$item->dialogue, ['texte' => $champs['message'], 'auteur' => $interne ? 'NTanova' : 'Demandeur', 'le' => now()->toIso8601String()]];
            }
            $item->status = $suivant;
            $item->revision++;
            $item->save();
            $item->tracer($acteur, $geste);
            // L'invitation a son propre courriel ; une question ou un refus n'en avaient pas.
            if (in_array($suivant, ['precision', 'refusee'], true)) {
                // Après la validation seulement : la relecture d'un refus joue ce geste à blanc, puis le défait.
                DB::afterCommit(fn () => $item->user->notify(new ReponseRepresentation($item->campus->institution->name ?? 'votre école', $suivant === 'refusee')));
            }
        }, 3);
    }

    /** Ce qui empêche d'inviter la personne, tant que ce n'est pas réglé : la page le dit avant l'envoi, et le geste le refuse. */
    public static function empechement(RepresentationRequest $item, Campus $site): ?string
    {
        return match (true) {
            RepresentationRequest::query()->ouvertes()->where('campus_id', $site->id)->where('role', $item->role)->where('id', '!=', $item->id)->exists() => 'Plusieurs personnes demandent ce rôle ici. Vérifie chacune, puis refuse celles que tu écartes avant d’inviter.',
            SchoolMembership::query()->nonEchus()->covering($site)->where('role', RoleEcole::Directeur)->exists() => 'Une direction est déjà en poste ici : c’est à elle d’inviter son équipe. Pour la remplacer, passe par la page des directions.',
            SchoolInvitation::query()->pending()->where('institution_id', $site->institution_id)
                ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))->where('role', $item->role)->exists() => 'Une invitation pour ce rôle attend déjà une réponse ici. Annule-la d’abord si elle ne vise pas la bonne personne.',
            default => null,
        };
    }

    /** @param array<string,mixed> $champs */
    private function verifier(User $acteur, RepresentationRequest $item, array $champs, bool $essai): void
    {
        $beneficiaire = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($item->user_id);
        $site = Campus::query()->active()->lockForUpdate()->findOrFail($item->campus_id);
        $canal = CanalVerification::from($champs['canal']);
        if (! in_array($canal, [CanalVerification::Appel, CanalVerification::SurPlace], true) || blank($champs['note']) || Carbon::parse($champs['date'])->toDateString() > DatesScolaires::aujourdhui() || ! ($champs['independant'] ?? false)) {
            throw ValidationException::withMessages(['canal' => 'Vérifie la fonction par un contact indépendant ou une rencontre.']);
        }
        if ($empechement = self::empechement($item, $site)) {
            throw ValidationException::withMessages(['canal' => $empechement]);
        }
        try {
            $invitation = $this->inviter->handle($acteur, $beneficiaire->email, $item->role, $site->institution, $site, $canal, $champs['date'], 'Représentation vérifiée dans le dossier associé.', administration: true, essai: $essai);
        } catch (InvitationImpossible $refus) {
            throw ValidationException::withMessages(['invitation' => $refus->getMessage()]);
        }
        abort_unless($invitation->recipient_id === $beneficiaire->id, 409);
        $item->verification_channel = $canal->value;
        $item->verified_on = $champs['date'];
        $item->verification_note = $champs['note'];
        $item->school_invitation_id = $invitation->id;
    }
}
