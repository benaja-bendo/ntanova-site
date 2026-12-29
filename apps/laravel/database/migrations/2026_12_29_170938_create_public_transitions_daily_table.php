<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_transitions_daily', function (Blueprint $table): void {
            $etapes = ['accueil', 'annuaire', 'recherche', 'carte', 'fiche', 'lieu', 'rubrique', 'contact', 'partage'];
            $table->date('day');
            $table->enum('previous_step', $etapes);
            $table->enum('next_step', $etapes);
            $table->unsignedInteger('hits');
            $table->primary(['day', 'previous_step', 'next_step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_transitions_daily');
    }
};
