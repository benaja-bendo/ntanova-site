<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('role:attribuer {email : Adresse du compte} {role : fonction NTanova ou relais}')]
#[Description('Attribue un rôle global à un compte (premier administrateur, dépannage)')]
class AttribuerRole extends ModifieRole
{
    protected function appliquer(User $compte, Role $role): bool
    {
        if ($compte->hasRole($role)) {
            return false;
        }

        $compte->assignRole($role);

        return true;
    }

    protected function geste(): string
    {
        return 'attribuer';
    }

    protected function journal(): string
    {
        return 'Rôle attribué';
    }

    protected function succes(): string
    {
        return 'Rôle attribué.';
    }

    protected function dejaFait(): string
    {
        return 'Ce compte a déjà ce rôle : rien à faire.';
    }
}
