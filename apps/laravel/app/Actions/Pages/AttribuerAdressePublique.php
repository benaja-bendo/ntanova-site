<?php

namespace App\Actions\Pages;

use App\Enums\Publication;
use App\Models\Campus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mécanisme unique d'attribution du numéro public et du slug stable d'un site.
 * Garantit l'unicité et la non-réutilisation via le verrou sur `campus_public_numbers`.
 */
final class AttribuerAdressePublique
{
    public function handle(Campus $site): void
    {
        if ($site->public_number !== null) {
            return;
        }

        abort_unless($site->publication === Publication::Brouillon, 409);

        DB::statement('lock table campus_public_numbers in share row exclusive mode');

        do {
            $numero = random_int(100000, 999999);
        } while (DB::table('campus_public_numbers')->where('number', $numero)->exists());

        $site->loadMissing('institution');
        $site->public_number = $numero;
        $site->public_slug = Str::slug($site->institution->name.' '.$site->label) ?: 'ecole';
    }
}
