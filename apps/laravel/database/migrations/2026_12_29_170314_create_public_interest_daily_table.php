<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_interest_daily', function (Blueprint $table): void {
            $table->date('day');
            $table->foreignUuid('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->enum('target', [
                'cours', 'frais', 'inscriptions', 'classes', 'photos', 'lieu', 'sites',
                'telephone', 'whatsapp', 'question', 'itineraire', 'site_web', 'facebook',
            ]);
            $table->unsignedInteger('hits');
            $table->primary(['campus_id', 'day', 'target']);
            $table->index('day');
        });
    }

    /** Retirer ce lot efface seulement les détails des clics, les totaux historiques restent. */
    public function down(): void
    {
        Schema::dropIfExists('public_interest_daily');
    }
};
