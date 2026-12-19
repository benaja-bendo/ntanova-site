<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as RoleModel;

abstract class ModifieRole extends Command
{
    /**
     * Applique le geste à un compte et à un rôle connus, ou refuse avec un message.
     */
    public function handle(): int
    {
        $role = Role::tryFrom((string) $this->argument('role'));

        if ($role === null) {
            $this->error('Rôle inconnu. Rôles possibles : '.implode(', ', array_column(Role::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $compte = User::query()->where('email', Str::lower((string) $this->argument('email')))->first();

        if ($compte === null) {
            $this->error('Aucun compte ne porte cette adresse.');

            return self::FAILURE;
        }

        RoleModel::findOrCreate($role->value, 'web');

        if ($this->appliquer($compte, $role)) {
            activity('roles')
                ->causedByAnonymous()
                ->performedOn($compte)
                ->withProperties(['par' => 'console', 'role' => $role->value, 'geste' => $this->geste()])
                ->log($this->journal());
            $this->info($this->succes());
        } else {
            $this->info($this->dejaFait());
        }

        return self::SUCCESS;
    }

    /** Retourne vrai si le rôle du compte a changé. */
    abstract protected function appliquer(User $compte, Role $role): bool;

    abstract protected function geste(): string;

    abstract protected function journal(): string;

    abstract protected function succes(): string;

    abstract protected function dejaFait(): string;
}
