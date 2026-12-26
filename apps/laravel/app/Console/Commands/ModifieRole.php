<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

        $changer = function () use ($compte, $role): bool {
            $compte = User::query()->lockForUpdate()->findOrFail($compte->id);
            $role->preparer();
            if (! $this->appliquer($compte, $role)) {
                return false;
            }
            activity('roles')
                ->causedByAnonymous()
                ->performedOn($compte)
                ->withProperties(['par' => 'console', 'role' => $role->value, 'geste' => $this->geste()])
                ->log($this->journal());

            return true;
        };
        try {
            $change = DB::transaction($changer);
        } catch (DomainException $refus) {
            $this->error($refus->getMessage());

            return self::FAILURE;
        }

        if ($change) {
            $this->info($this->succes());
        } else {
            $this->info($this->dejaFait());
        }

        return self::SUCCESS;
    }

    /**
     * Retourne vrai si le rôle du compte a changé. Un refus se lève : tout est défait, et sa phrase s'affiche.
     *
     * @throws DomainException
     */
    abstract protected function appliquer(User $compte, Role $role): bool;

    abstract protected function geste(): string;

    abstract protected function journal(): string;

    abstract protected function succes(): string;

    abstract protected function dejaFait(): string;
}
