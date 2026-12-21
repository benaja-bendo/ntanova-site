<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** La projection s’efface au retrait. Seule la décision interne conserve son état précédent chiffré. */
    public function up(): void
    {
        Schema::table('publication_decisions', fn (Blueprint $table) => $table->text('private_snapshot')->nullable());
    }

    public function down(): void
    {
        if (DB::table('publication_decisions')->whereNotNull('private_snapshot')->exists()) {
            throw new LogicException('Des retraits sont archivés. Restaurer une sauvegarde vérifiée avant tout retour.');
        }
        Schema::table('publication_decisions', fn (Blueprint $table) => $table->dropColumn('private_snapshot'));
    }
};
