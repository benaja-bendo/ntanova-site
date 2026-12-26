<?php

namespace App\Actions\Acces;

use App\Enums\Role;
use App\Models\User;
use App\Support\Acces\Consequence;
use App\Support\Enseignement;

/** Ce que change une fonction interne, la messagerie ou la collecte d'une personne. */
final class ConsequencesCompte
{
    use Reperes;

    public function fonction(User $compte, Role $role, bool $ajout): Consequence
    {
        $autres = array_values(array_filter($this->fonctions($compte), fn (Role $un): bool => $un !== $role));
        $perdu = $ajout ? null : $role->nePermetPlus($autres);
        $restent = $autres === [] ? null : 'Ses autres fonctions restent : '.implode(', ', array_map(fn (Role $un): string => $un->libelle(), $autres)).'.';

        return new Consequence(
            ($ajout ? 'Donner la fonction « ' : 'Retirer la fonction « ').$role->libelle().' » ?',
            $compte->name.match (true) {
                $ajout => ' pourra '.$role->permet(),
                $perdu === null => ' perdra cette fonction, mais ses autres fonctions lui laissent les mêmes gestes',
                default => ' ne pourra plus '.$perdu,
            }.'.',
            ['Personne' => $this->personne($compte), 'Équipe' => 'NTanova, aucune école en particulier', ($ajout ? 'Fonction' : 'Fonction retirée') => $role->libelle()],
            $ajout ? 'Confirmer et donner' : 'Confirmer le retrait',
            array_values(array_filter([
                $restent,
                $ajout && ! $compte->hasEnabledTwoFactorAuthentication() ? 'Avant d’entrer, cette personne devra activer la double vérification.' : null,
                'Ses accès dans des écoles ne changent pas.',
            ])),
            $ajout || $autres !== [] ? null : 'C’est sa seule fonction : cette personne n’entrera plus dans l’administration.',
            ! $ajout,
        );
    }

    public function messagerie(User $compte, bool $suspendre): Consequence
    {
        return new Consequence(
            $suspendre ? 'Suspendre l’envoi de messages ?' : 'Rétablir l’envoi de messages ?',
            $compte->name.($suspendre ? ' ne pourra plus écrire à aucune école.' : ' pourra de nouveau écrire aux écoles.'),
            ['Personne' => $this->personne($compte), 'Accès' => 'Messages aux écoles, toutes les écoles'],
            $suspendre ? 'Confirmer la suspension' : 'Confirmer le retour',
            $suspendre ? ['Cette personne peut encore lire ses anciens échanges.', 'Ses autres accès ne changent pas.'] : ['Ses autres accès ne changent pas.'],
            retire: $suspendre,
        );
    }

    public function collecte(User $compte, bool $suspendre, ?string $message): Consequence
    {
        return new Consequence(
            ($suspendre ? 'Suspendre' : 'Rétablir').' la collecte '.Enseignement::de($compte->name).' ?',
            $compte->name.($suspendre ? ' ne pourra plus relever d’école, tout de suite.' : ' pourra de nouveau relever des écoles, tout de suite.'),
            ['Personne' => $this->personne($compte), 'Rôle' => 'Relais, sans école en particulier'],
            $suspendre ? 'Confirmer la suspension' : 'Confirmer le retour',
            array_values(array_filter([
                $suspendre && $message ? 'La personne lira : « '.$message.' »' : null,
                $suspendre ? 'Les relevés déjà envoyés restent, et ce qu’elle a gagné reste dû.' : null,
                'Ses accès dans des écoles ne changent pas.',
            ])),
            retire: $suspendre,
        );
    }

    /** @return list<Role> les fonctions dans l'équipe NTanova, sans le relais */
    public function fonctions(User $compte): array
    {
        $noms = $compte->roles()->where('guard_name', 'web')->pluck('name')->all();

        return array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Relais && in_array($role->value, $noms, true)));
    }
}
