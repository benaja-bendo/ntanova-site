<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Complément facultatif du jeu local. Ne change aucun mandat ni compte existant. */
final class CentreFictifSeeder extends Seeder
{
    public function run(): void
    {
        $secret = (string) getenv('NTANOVA_SECRET_FICTIF');
        if (! app()->isLocal() || ! in_array(parse_url(config('app.url'), PHP_URL_HOST), ['127.0.0.1', 'ntanova.localhost', 'ntanova.test'], true)
            || DB::connection()->getDatabaseName() !== 'ntanova_fictive'
            || ! DB::scalar("select inet_server_addr() is null and current_user in ('public_fictif','espaces')")
            || ! is_dir((string) getenv('NTANOVA_ENV_DIR')) || strlen($secret) < 16) {
            throw new LogicException('Atelier fictif isolé et secret de démonstration requis.');
        }

        DB::transaction(function () use ($secret): void {
            $centre = Campus::query()->publiques()->where('public_number', 700001)
                ->where('public_slug', 'centre-linguistique-les-palmiers')->lockForUpdate()->sole();
            if ($centre->memberships()->exists()) {
                throw new LogicException('Le centre possède déjà une équipe.');
            }
            $direction = $this->compte('centre', 'Direction des Palmiers', $secret);
            SchoolMembership::factory()->directeurDuSite($centre)->for($direction)->create();
            if (! User::query()->where('email', 'visite@exemple.test')->exists()) {
                $this->compte('visite', 'Visite fictive', $secret);
            }
            foreach ([Role::Relecteur, Role::Decideur, Role::Publication] as $role) {
                $this->compte($role->value, 'Atelier '.$role->value, $secret)->assignRole($role->preparer());
            }
        });
    }

    private function compte(string $alias, string $nom, string $secret): User
    {
        return User::factory()->create(['email' => $alias.'@exemple.test', 'name' => $nom, 'password' => $secret]);
    }
}
