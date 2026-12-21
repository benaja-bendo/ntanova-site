<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** La date du profil est la plus récente des deux. Elle ne prouve pas l'origine d'une rubrique. */
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->string('shifts_source')->nullable();
            $table->date('shifts_declared_on')->nullable();
            $table->string('languages_source')->nullable();
            $table->date('languages_declared_on')->nullable();
        });
        Schema::table('campus_programs', fn (Blueprint $table) => $table->string('origin')->nullable());
        Schema::table('institutions', fn (Blueprint $table) => $table->boolean('facebook_public')->default(false));
    }

    public function down(): void
    {
        if (DB::table('campuses')->whereNotNull('shifts_source')->orWhereNotNull('shifts_declared_on')
            ->orWhereNotNull('languages_source')->orWhereNotNull('languages_declared_on')->exists()
            || DB::table('campus_programs')->whereNotNull('origin')->exists()
            || DB::table('institutions')->where('facebook_public', true)->exists()) {
            throw new LogicException('Des sources ou des autorisations existent. Restaurer une sauvegarde vérifiée avant tout retour.');
        }
        Schema::table('institutions', fn (Blueprint $table) => $table->dropColumn('facebook_public'));
        Schema::table('campus_programs', fn (Blueprint $table) => $table->dropColumn('origin'));
        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn([
            'shifts_source', 'shifts_declared_on', 'languages_source', 'languages_declared_on',
        ]));
    }
};
