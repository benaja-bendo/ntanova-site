<?php

namespace App\Enums;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as RoleModel;

enum Role: string
{
    case Administrateur = 'administrateur';
    case Relais = 'relais';
    case Relecteur = 'relecteur';
    case Decideur = 'decideur';
    case Publication = 'publication';
    case GestionnaireAcces = 'gestionnaire_acces';
    case Assistance = 'assistance';

    /** @return list<PermissionInterne> */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrateur => PermissionInterne::cases(),
            self::Relais => [],
            self::Relecteur => [PermissionInterne::Entrer, PermissionInterne::Relire],
            self::Decideur => [PermissionInterne::Entrer, PermissionInterne::Relire, PermissionInterne::Decider],
            self::Publication => [PermissionInterne::Entrer, PermissionInterne::Publier],
            self::GestionnaireAcces => [PermissionInterne::Entrer, PermissionInterne::Acces],
            self::Assistance => [PermissionInterne::Entrer, PermissionInterne::Assister],
        };
    }

    /** @return list<self> */
    public static function delegables(): array
    {
        return [self::Relecteur, self::Decideur, self::Publication, self::Assistance];
    }

    public function preparer(): \Spatie\Permission\Contracts\Role
    {
        $role = RoleModel::findOrCreate($this->value, 'web');
        $role->syncPermissions(array_map(
            fn (PermissionInterne $droit) => Permission::findOrCreate('interne.'.$droit->value, 'web'),
            $this->permissions()
        ));

        return $role;
    }
}
