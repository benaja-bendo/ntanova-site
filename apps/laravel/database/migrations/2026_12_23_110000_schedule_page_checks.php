<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CIRCUITS = [
        'page_proposals' => 'diffusee', 'program_proposals' => 'diffusee', 'campus_section_proposals' => 'diffusee',
        'campus_publication_proposals' => 'publiee', 'publication_agreements' => 'diffuse',
    ];

    private const DEJA_COMPTES = ['campus_section_proposals', 'campus_publication_proposals'];

    /** Chaque publication garde ses essais et l'heure du prochain ; un ancien échec repart de zéro. */
    public function up(): void
    {
        foreach (self::CIRCUITS as $nom => $attente) {
            Schema::table($nom, function (Blueprint $table) use ($nom): void {
                if ($nom === 'page_proposals') {
                    $table->timestampTz('observed_at')->nullable();
                }
                if (! in_array($nom, self::DEJA_COMPTES, true)) {
                    $table->unsignedSmallInteger('check_attempts')->default(0);
                }
                $table->timestampTz('next_check_at')->nullable();
            });
            DB::table($nom)->where('status', 'echec')->update(['status' => $attente, 'check_attempts' => 0]);
        }
        DB::table('page_proposals')->where('status', 'constatee')->update(['observed_at' => DB::raw('updated_at')]);
        foreach (self::DEJA_COMPTES as $nom) {
            DB::table($nom)->whereNotNull('last_check_error')->update(['last_check_error' => null]);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CIRCUITS) as $nom) {
            Schema::table($nom, fn (Blueprint $table) => $table->dropColumn([
                'next_check_at',
                ...(in_array($nom, self::DEJA_COMPTES, true) ? [] : ['check_attempts']),
                ...($nom === 'page_proposals' ? ['observed_at'] : []),
            ]));
        }
    }
};
