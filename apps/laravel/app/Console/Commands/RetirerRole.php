<?php

namespace App\Console\Commands;

use App\Enums\PermissionInterne;
use App\Enums\Role;
use App\Models\User;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Spatie\Permission\Models\Role as RoleModel;

#[Signature('role:retirer {email : Adresse du compte} {role : fonction NTanova ou relais}')]
#[Description('Retire un rôle global à un compte')]
class RetirerRole extends ModifieRole
{
    protected function appliquer(User $compte, Role $role): bool
    {
        if (! $compte->hasRole($role)) {
            return false;
        }

        $acces = PermissionInterne::Acces;
        $gerants = array_column(array_filter(Role::cases(), fn (Role $un): bool => in_array($acces, $un->permissions(), true)), 'value');
        // Deux retraits en même temps se suivent : sans ce verrou, chacun compterait sur l'autre personne.
        RoleModel::query()->whereIn('name', $gerants)->orderBy('id')->lockForUpdate()->get();
        $gerait = $compte->peutEnInterne($acces->value);
        $compte->removeRole($role);
        if ($gerait && ! User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', $gerants))->lazy()->contains(fn (User $un): bool => $un->peutEnInterne($acces->value))) {
            throw new DomainException('C’est la dernière personne qui peut gérer les accès : rien n’a changé. Donne d’abord ce droit à une autre personne avec role:attribuer.');
        }

        return true;
    }

    protected function geste(): string
    {
        return 'retirer';
    }

    protected function journal(): string
    {
        return 'Rôle retiré';
    }

    protected function succes(): string
    {
        return 'Rôle retiré.';
    }

    protected function dejaFait(): string
    {
        return 'Ce compte n’a pas ce rôle : rien à faire.';
    }
}
