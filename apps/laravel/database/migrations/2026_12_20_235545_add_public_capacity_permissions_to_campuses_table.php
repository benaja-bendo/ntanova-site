<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->boolean('show_openings_public')->default(false);
            $table->boolean('show_class_sizes_public')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('campuses')->where('show_openings_public', true)->orWhere('show_class_sizes_public', true)->exists()) {
            throw new LogicException('Des autorisations sont enregistrées. Conserver une sauvegarde vérifiée avant tout retour.');
        }

        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn(['show_openings_public', 'show_class_sizes_public']));
    }
};
