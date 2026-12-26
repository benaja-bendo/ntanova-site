<?php

namespace App\Actions\Acces;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Support\Acces\Consequence;
use App\Support\AccesEnPhrases;
use App\Support\Enseignement;

/** Ce que change une invitation que l'on envoie, que l'on refuse ou que l'on annule. */
final class ConsequencesInvitation
{
    use Reperes;

    public function inviter(string $email, RoleEcole $role, Institution $ecole, ?Campus $site, ?string $message = null): Consequence
    {
        $compte = $this->compte($email);
        $qui = $compte->name ?? 'La personne à cette adresse';
        $lieu = $this->lieu($ecole, $site);

        return new Consequence(
            'Inviter '.($compte->name ?? $email).' ?',
            $qui.' recevra une invitation. En l’acceptant, cette personne '.($role === RoleEcole::Directeur ? 'dirigera ' : 'gérera la page de ').$lieu.'.',
            ['Personne' => $this->personne($compte, $email), 'École' => $lieu, 'Rôle' => $role->libelle()],
            'Confirmer et inviter',
            array_values(array_filter([
                AccesEnPhrases::phrase($role, []),
                'Tant que l’invitation n’est pas acceptée, rien ne s’ouvre. Elle dure '.SchoolInvitation::VALIDITE_EN_JOURS.' jours.',
                $message ? 'La personne lira : « '.$message.' »' : null,
            ])),
        );
    }

    public function refuser(RepresentationRequest $demande, string $message): Consequence
    {
        $personne = $demande->user;
        $lieu = $this->lieu($demande->campus->institution()->withTrashed()->firstOrFail(), $demande->campus);
        $autres = SchoolMembership::query()->nonEchus()->where('user_id', $personne->id)->count();

        return new Consequence(
            'Refuser la demande de '.$personne->name.' ?',
            $personne->name.' n’aura pas d’accès à '.$lieu.' par cette demande, et elle sera close.',
            ['Personne' => $this->personne($personne), 'École' => $lieu, 'Rôle demandé' => $demande->role->libelle()],
            'Confirmer le refus',
            array_values(array_filter([
                'La personne lira : « '.$message.' »',
                $autres ? 'Ses autres accès ne changent pas ('.$autres.').' : null,
                'Elle pourra faire une nouvelle demande.',
            ])),
            retire: true,
        );
    }

    public function annuler(SchoolInvitation $invitation): Consequence
    {
        $compte = $this->compte($invitation->email);
        $lieu = $this->lieu($invitation->institution, $invitation->campus);
        // La date de départ de la direction en poste a été écrite à l'envoi : annuler l'invitation ne la reprend pas.
        $sortant = $invitation->predecessor_id && $invitation->takes_office_at?->isFuture() ? SchoolMembership::query()->with('user')->find($invitation->predecessor_id) : null;

        return new Consequence(
            'Annuler l’invitation de '.($compte->name ?? $invitation->email).' ?',
            ($compte->name ?? $invitation->email).' ne pourra plus accepter cette invitation pour '.$lieu.'.',
            ['Personne' => $this->personne($compte, $invitation->email), 'École' => $lieu, 'Rôle proposé' => $invitation->libelle()],
            'Confirmer l’annulation',
            ['Ses autres accès ne changent pas.'],
            $sortant?->ends_at?->equalTo($invitation->takes_office_at)
                ? $sortant->user->name.' perdra quand même la direction le '.Enseignement::date($sortant->ends_at->copy()->timezone('Africa/Brazzaville')).'. Sans autre nomination, plus personne ne dirigera ce lieu.' : null,
            true,
        );
    }
}
