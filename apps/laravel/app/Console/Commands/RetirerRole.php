<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('role:retirer {email : Adresse du compte} {role : fonction NTanova ou relais}')]
#[Description('Retire un rôle global à un compte')]
class RetirerRole extends ModifieRole
{
    protected function appliquer(User $compte, Role $role): bool
    {
        if (! $compte->hasRole($role)) {
            return false;
        }

        $compte->removeRole($role);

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
