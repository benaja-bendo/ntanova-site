<?php

namespace App\Actions\Invitations;

use App\Actions\Mandats\InviterSelonModele;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Plusieurs invitations d'un coup, chacune à une adresse, avec l'accès le plus limité. Les règles restent celles d'une
 * invitation seule : cette classe lit la liste, dit l'état de chaque ligne, puis les envoie une par une.
 */
final class InviterPlusieurs
{
    public const PRETE = 'Prête';

    public function __construct(private InviterSelonModele $inviter) {}

    /**
     * Une ligne ne parle que de ce que cette direction voit déjà : jamais d'un compte, ni d'une autre école.
     *
     * @return Collection<int,array{adresse:string,etat:string}>
     *
     * @throws ValidationException
     */
    public function verifier(User $acteur, SchoolMembership $direction, string $siteId, string $liste): Collection
    {
        $lignes = collect(preg_split('/[\r\n,;]+/', $liste) ?: [])->map(fn (string $ligne): string => Str::squish($ligne))->filter()->values();
        if ($lignes->isEmpty()) {
            throw ValidationException::withMessages(['liste' => 'Collez au moins une adresse e-mail.']);
        }
        if ($lignes->count() > InviterDansUneEcole::LIMITE_PAR_HEURE) {
            throw ValidationException::withMessages(['liste' => 'Vous avez collé '.$lignes->count().' lignes. Gardez-en '.InviterDansUneEcole::LIMITE_PAR_HEURE.' au plus, puis envoyez les autres dans une heure.']);
        }
        $invitations = SchoolInvitation::query()->managedBy($acteur, $direction)->where('campus_id', $siteId)->with('membership')->get()->groupBy('email');
        $vues = [];

        return $lignes->map(function (string $ligne) use ($acteur, $invitations, &$vues): array {
            // « Prénom Nom <adresse> », tel que le copie une messagerie.
            $adresse = Str::lower(preg_match('/<([^<>\s]+@[^<>\s]+)>$/', $ligne, $trouvee) ? $trouvee[1] : $ligne);
            if (Validator::make(['email' => $adresse], ['email' => 'email|max:254'])->fails()) {
                return ['adresse' => Str::limit($ligne, 80), 'etat' => 'Adresse mal écrite'];
            }
            $deja = $invitations->get($adresse, collect());
            $etat = match (true) {
                isset($vues[$adresse]) => 'Écrite deux fois',
                $adresse === Str::lower($acteur->email) => 'Votre propre adresse',
                $deja->contains(fn (SchoolInvitation $i) => $i->effectiveStatus() === StatutInvitation::EnAttente) => 'Déjà invitée, sans réponse',
                $deja->contains(fn (SchoolInvitation $i) => $i->membership && ! $i->membership->revoked_at && ! $i->membership->ends_at?->isPast()) => 'Déjà dans votre équipe',
                default => self::PRETE,
            };
            $vues[$adresse] = true;

            return ['adresse' => $adresse, 'etat' => $etat];
        });
    }

    public function restantes(User $acteur): int
    {
        return RateLimiter::remaining('invitations:'.$acteur->id, InviterDansUneEcole::LIMITE_PAR_HEURE);
    }

    /** L'heure, à Brazzaville, où la limite se relâche. */
    public function reprise(User $acteur): string
    {
        return now()->addSeconds(RateLimiter::availableIn('invitations:'.$acteur->id))->ceilMinute()->timezone('Africa/Brazzaville')->format('H \h i');
    }

    /**
     * La liste est relue ici : ce que l'écran a affiché avant ne fait pas foi.
     *
     * @return array{envoyees:int,refusees:list<array{adresse:string,etat:string}>}
     *
     * @throws ValidationException
     */
    public function envoyer(User $acteur, SchoolMembership $direction, string $siteId, string $liste): array
    {
        $envoyees = 0;
        $refusees = [];
        foreach ($this->verifier($acteur, $direction, $siteId, $liste) as $ligne) {
            if ($ligne['etat'] === self::PRETE) {
                $ligne['etat'] = $this->restantes($acteur) === 0 ? 'Limite d’une heure atteinte' : $this->inviter($acteur, $direction, $siteId, $ligne['adresse']);
                if ($ligne['etat'] === null) {
                    $envoyees++;

                    continue;
                }
            }
            $refusees[] = ['adresse' => $ligne['adresse'], 'etat' => $ligne['etat']];
        }

        return ['envoyees' => $envoyees, 'refusees' => $refusees];
    }

    /** Rien, ou la raison du refus. Une adresse refusée n'arrête pas les suivantes. */
    private function inviter(User $acteur, SchoolMembership $direction, string $siteId, string $adresse): ?string
    {
        try {
            $this->inviter->handle($acteur, $direction, ['modele' => InviterSelonModele::LIMITE, 'email' => $adresse, 'campus_id' => $siteId]);
        } catch (InvitationImpossible $refus) {
            return $refus->getMessage();
        } catch (ValidationException $refus) {
            return (string) collect($refus->errors())->flatten()->first();
        }

        return null;
    }
}
