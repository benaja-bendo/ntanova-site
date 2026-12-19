<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_subject')->nullable()->unique();
            $table->string('password')->nullable()->change();
        });
        DB::statement('alter table users add constraint users_login_method check (password is not null or google_subject is not null)');

        Schema::table('school_memberships', function (Blueprint $table) {
            $table->boolean('can_authorize_public_phone')->default(false);
        });
        DB::statement("alter table school_memberships drop constraint school_memberships_role_known,
            add constraint school_memberships_role_known check (role in ('directeur', 'gestionnaire_de_page', 'responsable_de_page'))");

        Schema::create('import_snapshots', function (Blueprint $table) {
            $table->string('source')->primary();
            $table->string('fingerprint', 64);
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('google_subject')->exists()
            || DB::table('school_memberships')->where('can_authorize_public_phone', true)->orWhere('role', 'responsable_de_page')->exists()
            || DB::table('import_snapshots')->exists()) {
            throw new RuntimeException('La reprise a déjà servi. Restaurer la copie antérieure.');
        }
        Schema::drop('import_snapshots');
        DB::statement("alter table school_memberships drop constraint school_memberships_role_known,
            add constraint school_memberships_role_known check (role in ('directeur', 'gestionnaire_de_page'))");
        Schema::table('school_memberships', fn (Blueprint $table) => $table->dropColumn('can_authorize_public_phone'));
        DB::statement('alter table users drop constraint users_login_method');
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable(false)->change();
            $table->dropColumn('google_subject');
        });
    }
};
