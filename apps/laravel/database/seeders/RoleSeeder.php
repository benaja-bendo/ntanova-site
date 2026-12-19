<?php

namespace Database\Seeders;

use App\Enums\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Crée les rôles globaux, sans doublon si le seeder est rejoué.
     */
    public function run(): void
    {
        foreach (Role::cases() as $role) {
            $role->preparer();
        }
    }
}
