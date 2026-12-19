<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('institution_id')->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('campus_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('role');
            $table->string('status')->default('actif');
            $table->foreignUuid('granted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('granted_at')->useCurrent();
            $table->timestamp('status_changed_at')->useCurrent();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            // Le site appartient à l'établissement du mandat. Avec un site nul, la clé composite ne contraint rien.
            $table->foreign(['campus_id', 'institution_id'], 'school_memberships_campus_institution_foreign')
                ->references(['id', 'institution_id'])->on('campuses')
                ->restrictOnUpdate()->restrictOnDelete();
        });

        DB::statement("alter table school_memberships add constraint school_memberships_role_known check (role in ('directeur', 'gestionnaire_de_page'))");
        DB::statement("alter table school_memberships add constraint school_memberships_status_known check (status in ('actif', 'suspendu', 'retire'))");
        DB::statement("alter table school_memberships add constraint school_memberships_manager_has_campus check (role <> 'gestionnaire_de_page' or campus_id is not null)");
        DB::statement("alter table school_memberships add constraint school_memberships_revoked_matches_status check ((status = 'retire') = (revoked_at is not null))");

        DB::statement("create unique index school_memberships_open_unique on school_memberships (user_id, institution_id, campus_id, role) nulls not distinct where status in ('actif', 'suspendu')");
    }

    public function down(): void
    {
        Schema::dropIfExists('school_memberships');
    }
};
