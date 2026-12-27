<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Un compte fermé n'ouvre plus rien. Trente jours après, son nom et son adresse partent ; sa ligne reste, pour les décisions qui la citent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable()->index();
            $table->timestamp('erased_at')->nullable();
        });
        // Tout compte garde un moyen d'entrer, sauf celui qui est effacé.
        DB::statement('alter table users drop constraint users_login_method');
        DB::statement('alter table users add constraint users_login_method check (password is not null or google_subject is not null or erased_at is not null)');
        DB::statement('alter table users add constraint erased_account check (
            erased_at is null or (closed_at is not null and password is null and google_subject is null and email_verified_at is null))');
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('closed_at')->exists()) {
            throw new RuntimeException('Des comptes sont fermés : revenir en arrière les rouvrirait.');
        }
        DB::statement('alter table users drop constraint erased_account');
        DB::statement('alter table users drop constraint users_login_method');
        DB::statement('alter table users add constraint users_login_method check (password is not null or google_subject is not null)');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['closed_at', 'erased_at']));
    }
};
