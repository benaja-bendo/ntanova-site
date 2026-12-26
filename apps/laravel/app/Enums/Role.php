<?php

namespace App\Enums;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as RoleModel;

enum Role: string
{
    case Fondateur = 'fondateur';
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
            self::Fondateur => PermissionInterne::cases(),
            self::Administrateur => [
                PermissionInterne::Entrer,
                PermissionInterne::Relire,
                PermissionInterne::Decider,
                PermissionInterne::Publier,
                PermissionInterne::Acces,
                PermissionInterne::Assister,
            ],
            self::Relais => [],
            self::Relecteur => [PermissionInterne::Entrer, PermissionInterne::Relire],
            self::Decideur => [PermissionInterne::Entrer, PermissionInterne::Relire, PermissionInterne::Decider],
            self::Publication => [PermissionInterne::Entrer, PermissionInterne::Publier],
            self::GestionnaireAcces => [PermissionInterne::Entrer, PermissionInterne::Acces],
            self::Assistance => [PermissionInterne::Entrer, PermissionInterne::Assister],
        };
    }

    public function libelle(): string
    {
        return match ($this) {
            self::Fondateur => 'Fondateur',
            self::Administrateur => 'Administrateur',
            self::Relais => 'Relais',
            self::Relecteur => 'Relecture',
            self::Decideur => 'Décision et relecture',
            self::Publication => 'Publication',
            self::GestionnaireAcces => 'Gestion des accès',
            self::Assistance => 'Aide aux comptes',
        };
    }

    /** Ce que le rôle ouvre, à l'infinitif, pour le donner : « Pourra… ». Les droits eux-mêmes restent dans `permissions()`. */
    public function permet(): string
    {
        return match ($this) {
            self::Fondateur => 'tout faire dans l’administration',
            self::Administrateur => 'relire, décider, publier, gérer les accès et aider',
            self::Relais => 'relever des écoles sur le terrain',
            self::Relecteur => 'relire ce que les écoles envoient, sans décider ni publier',
            self::Decideur => 'relire et décider de ce que les écoles et les relais envoient, sans publier',
            self::Publication => 'mettre en ligne ce qui a été accepté, sans décider',
            self::GestionnaireAcces => 'donner et retirer des accès',
            self::Assistance => 'aider les personnes qui n’arrivent pas à entrer, sans donner d’accès',
        };
    }

    /**
     * Ce que l'on perd vraiment en retirant ce rôle : « Ne pourra plus… ». Rien quand les rôles qui restent ouvrent les mêmes gestes.
     *
     * @param  list<self>  $restent
     */
    public function nePermetPlus(array $restent): ?string
    {
        if ($this === self::Relais) {
            return 'relever d’école sur le terrain';
        }
        $gardes = array_merge(...array_map(fn (self $un): array => $un->permissions(), $restent));
        $perdus = array_values(array_filter(array_map(fn (PermissionInterne $un): ?string => in_array($un, $gardes, true) ? null : $un->geste(), $this->permissions())));
        $dernier = array_pop($perdus);

        return $perdus === [] ? $dernier : implode(', ', $perdus).' ni '.$dernier;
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
