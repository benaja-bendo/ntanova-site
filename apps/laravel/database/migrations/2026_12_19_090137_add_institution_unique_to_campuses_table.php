<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cible de la clé étrangère composite des mandats (site, établissement).
     */
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table) {
            $table->unique(['id', 'institution_id'], 'campuses_id_institution_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('campuses', function (Blueprint $table) {
            $table->dropUnique('campuses_id_institution_id_unique');
        });
    }
};
