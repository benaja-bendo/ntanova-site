<?php

namespace App\Actions\Acces;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Gouvernance\PasserDirection;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Support\Acces\Consequence;
use App\Support\AccesEnPhrases;
use App\Support\Enseignement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Ce que change une décision sur qui dirige une école, qui en est promoteur, ou qui entre dans son espace privé. */
final class ConsequencesDirection
{
    use Reperes;

    /**
     * Un promoteur ne lit que l'adresse qu'il a écrite : ni le nom du compte qui la porte, ni s'il y en a un.
     *
     * @param  array<string, mixed>  $champs
     */
    public function nommer(Institution $ecole, array $champs, bool $promoteur = false): Consequence
    {
        $site = $this->site($ecole, $champs['site'] ?? null);
        $compte = $promoteur ? null : $this->compte($champs['email']);
        $qui = $compte->name ?? 'la personne à cette adresse';
        $lieu = $this->lieu($ecole, $site);
        $sortant = SchoolMembership::query()->with('user')->find($champs['sortant'] ?? null);
        $effet = isset($champs['effet']) ? Carbon::parse($champs['effet'], 'Africa/Brazzaville') : null;
        $jour = $effet ? Enseignement::date($effet).' à '.$effet->format('H:i') : '';
        // Une invitation dure moins longtemps que certaines dates : la personne n'a pas jusqu'à la date pour répondre.
        $limite = now()->addDays(SchoolInvitation::VALIDITE_EN_JOURS)->timezone('Africa/Brazzaville');
        $tard = $effet?->gt($limite) ?? false;
        $phrase = match (true) {
            $sortant && $effet => 'Le '.$jour.', '.$sortant->user->name.' perdra la direction '.$this->ici($site).', et '.$qui.' la prendra si l’invitation est acceptée.',
            $sortant !== null => 'Dès que '.$qui.' accepte l’invitation, cette personne dirige '.$lieu.' et '.$sortant->user->name.' perd cette direction.',
            $effet !== null => Str::ucfirst($qui).' recevra une invitation. En l’acceptant, cette personne dirigera '.$lieu.' à partir du '.$jour.'.',
            default => Str::ucfirst($qui).' recevra une invitation. En l’acceptant, cette personne dirigera '.$lieu.'.',
        };

        return new Consequence(
            $sortant ? 'Remplacer '.$sortant->user->name.' à la direction ?' : 'Inviter '.($compte->name ?? $champs['email']).' à diriger ?',
            $phrase,
            ['Personne' => $promoteur ? Str::lower(trim($champs['email'])) : $this->personne($compte, $champs['email']), 'École' => $lieu, 'Rôle' => RoleEcole::Directeur->libelle()]
                + ($sortant ? ['À la place de' => $promoteur ? $sortant->user->name : $this->personne($sortant->user)] : []),
            'Confirmer et inviter',
            array_values(array_filter([
                AccesEnPhrases::phrase(RoleEcole::Directeur, []),
                $sortant ? 'Les autres accès '.Enseignement::de($sortant->user->name).' ne changent pas. Ses invitations encore sans réponse s’arrêteront avec sa direction.' : null,
                $sortant?->ends_at && ! $effet ? 'Le départ '.Enseignement::de($sortant->user->name).', prévu le '.Enseignement::date($sortant->ends_at).', est annulé : cette personne reste en poste jusqu’à l’acceptation.' : null,
                $tard ? Str::ucfirst($qui).' peut accepter jusqu’au '.Enseignement::date($limite).'. Ensuite l’invitation expire, et '.($promoteur ? 'vous pourrez' : 'tu pourras').' inviter de nouveau.' : null,
                $tard || ($effet && $sortant) ? null : 'Tant que l’invitation n’est pas acceptée, rien ne change. Elle dure '.SchoolInvitation::VALIDITE_EN_JOURS.' jours.',
            ])),
            $sortant && $effet ? 'Si '.($tard ? 'personne n’a accepté' : $qui.' n’a pas répondu').' avant cette date, '.$sortant->user->name.' s’en va quand même et ce poste de direction reste vide.' : null,
        );
    }

    /** @param array<string, mixed> $champs */
    public function verifier(Institution $ecole, array $champs): Consequence
    {
        $compte = $this->compte($champs['email']);
        $site = $this->site($ecole, $champs['site'] ?? null);
        $lieu = $this->lieu($ecole, $site);
        $qui = $compte->name ?? $champs['email'];

        return new Consequence(
            'Reconnaître '.$qui.' comme promoteur ?',
            'Après sa confirmation dans « Mon compte », '.$qui.' choisira qui dirige '.$lieu.', à la place de NTanova.',
            ['Personne' => $this->personne($compte, $champs['email']), 'École' => $lieu, 'Rôle' => 'Promoteur'],
            'Confirmer le promoteur',
            array_values(array_filter([
                'Un promoteur choisit la direction. Il n’ouvre ni la page ni les dossiers de l’école.',
                $this->nominationsAnnulees($ecole, $site?->id),
                'La direction en poste garde ses fonctions.',
            ])),
        );
    }

    public function terminer(Institution $ecole, SchoolOwnership $titre): Consequence
    {
        $lieu = $this->lieu($ecole, $titre->campus);
        $autres = SchoolOwnership::query()->concerne($ecole->id, $titre->campus_id)->whereKeyNot($titre->id)->exists();

        return new Consequence(
            'Retirer '.$titre->user->name.' des promoteurs ?',
            $titre->user->name.' ne pourra plus choisir qui dirige '.$lieu.'.',
            ['Personne' => $this->personne($titre->user), 'École' => $lieu, 'Rôle retiré' => 'Promoteur'],
            'Confirmer la fin du titre',
            array_values(array_filter([
                $this->nominationsAnnulees($ecole, $titre->campus_id),
                'Ses autres accès et la direction en poste ne changent pas.',
            ])),
            $autres ? null : 'C’est le dernier promoteur de ce lieu : NTanova examinera de nouveau chaque nomination.',
            true,
        );
    }

    public function ouvrir(Institution $ecole, ?string $id): Consequence
    {
        $site = $this->site($ecole, $id);
        $lieu = $this->lieu($ecole, $site);
        $direction = SchoolMembership::query()->direction($ecole->id, $id)->enCours()->with('user')->first();

        return new Consequence(
            'Ouvrir un désaccord sur la direction ?',
            'Tant que ce désaccord est ouvert, personne ne pourra être nommé à la direction '.$this->ici($site).'.',
            ['École' => $lieu, 'Direction en poste' => $direction ? $this->personne($direction->user) : 'Personne sur ce poste'],
            'Confirmer et geler les nominations',
            array_values(array_filter([
                $direction ? $direction->user->name.' garde ses fonctions.' : null,
                $this->nominationsAnnulees($ecole, $id),
                DesaccordOuvert::A_L_OUVERTURE,
            ])),
            retire: true,
        );
    }

    public function clore(Institution $ecole, GovernanceCase $cas): Consequence
    {
        $lieu = $this->lieu($ecole, $cas->campus);
        $autre = GovernanceCase::query()->where('institution_id', $ecole->id)->whereNull('closed_at')->whereKeyNot($cas->id)
            ->when($cas->campus_id, fn ($q) => $q->where(fn ($lieu) => $lieu->whereNull('campus_id')->orWhere('campus_id', $cas->campus_id)))->exists();
        $reste = $autre || GovernanceCase::query()->where('institution_id', $ecole->id)->whereNull('closed_at')->whereKeyNot($cas->id)->exists();
        $direction = SchoolMembership::query()->direction($ecole->id, $cas->campus_id)->enCours()->with('user')->first();

        return new Consequence(
            'Clore ce désaccord ?',
            'Le désaccord sur '.$lieu.' sera clos sans nommer personne'.($autre ? '. Les nominations y restent bloquées.' : ', et une direction pourra de nouveau y être nommée.'),
            ['École' => $lieu, 'Direction en poste' => $direction ? $this->personne($direction->user) : 'Personne sur ce poste'],
            'Confirmer la fin du désaccord',
            [
                'Les nominations annulées à son ouverture ne reviennent pas.',
                // Un autre désaccord sur cette école, même pour un autre lieu, garde encore tout en attente.
                $reste ? DesaccordOuvert::RESTE_EN_ATTENTE : DesaccordOuvert::A_LA_CLOTURE,
            ],
        );
    }

    public function espace(Institution $ecole, string $id, string $statut): Consequence
    {
        $site = Campus::query()->where('institution_id', $ecole->id)->findOrFail($id);
        $lieu = $this->lieu($ecole, $site);
        $acces = SchoolMembership::query()->open()->covering($site)->with(['user', 'fonction'])->orderBy('role')->orderBy('id')->get()->unique('user_id');
        $nombre = Enseignement::nombre($acces->count(), 'personne', 'personnes');
        $noms = $acces->take(5)->map(fn (SchoolMembership $un): string => $un->user->name.' ('.$un->libelle().')')->implode(', ').($acces->count() > 5 ? ', et '.($acces->count() - 5).' de plus' : '');
        $suspend = $statut === 'suspendu';

        return new Consequence(
            ($suspend ? 'Suspendre' : 'Ouvrir').' l’espace privé ?',
            $suspend ? 'Plus personne n’entrera dans l’espace privé de cette école tant qu’il est suspendu.'
                : 'Les personnes qui ont un accès actif entreront dans l’espace privé de cette école.',
            ['École' => $lieu, ($suspend ? 'Perdent l’entrée' : 'Pourront entrer') => $acces->isEmpty() ? 'Aucune équipe pour le moment' : $nombre.' : '.$noms],
            $suspend ? 'Confirmer la suspension' : 'Confirmer l’ouverture',
            $suspend ? ['Rien n’est effacé, et personne ne perd son rôle : l’espace se rouvre ici.', 'La page publique de l’école ne change pas.'] : ['La page publique de l’école ne change pas.'],
            $suspend && $acces->contains(fn (SchoolMembership $un): bool => $un->role === RoleEcole::Directeur) ? 'La direction de l’école aussi reste dehors.' : null,
            $suspend,
        );
    }

    /** Le nom est déjà dans les repères : la phrase n'a pas à s'accorder avec lui. */
    private function ici(?Campus $site): string
    {
        return $site ? 'de ce lieu' : 'de cette école';
    }

    private function site(Institution $ecole, ?string $id): ?Campus
    {
        return $id ? Campus::query()->where('institution_id', $ecole->id)->findOrFail($id) : null;
    }

    private function nominationsAnnulees(Institution $ecole, ?string $site): ?string
    {
        $noms = PasserDirection::aVenir($ecole->id, $site)->pluck('email');

        return $noms->isEmpty() ? null : ($noms->count() > 1 ? 'Les nominations à venir seront annulées : ' : 'La nomination à venir sera annulée : ').$noms->implode(', ').'.';
    }
}
