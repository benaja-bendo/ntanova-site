<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_search_daily', function (Blueprint $table): void {
            // Compteurs par jour. Seuls les mots que l'annuaire connaît déjà ; le texte tapé n'est jamais gardé.
            $table->date('day');
            $table->string('words', 160);
            $table->boolean('other_words');
            $table->boolean('found');
            $table->unsignedInteger('hits');
            $table->timestamp('updated_at');
            $table->primary(['day', 'words', 'other_words', 'found']);
        });
        DB::statement("alter table public_search_daily add constraint public_search_daily_valide check (hits > 0 and (words <> '' or other_words))");
    }

    public function down(): void
    {
        Schema::dropIfExists('public_search_daily');
    }
};
