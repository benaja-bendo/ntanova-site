<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_authorizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('academic_link_id');
            $table->uuid('enrollment_id');
            $table->uuid('user_id');
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->foreignUuid('verified_by')->constrained('users')->restrictOnDelete();
            $table->string('method', 24);
            $table->jsonb('permissions');
            $table->timestamp('starts_at');
            $table->timestamp('review_at');
            $table->timestamp('ends_at');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->foreign(['academic_link_id', 'enrollment_id', 'user_id'], 'family_link_scope')->references(['id', 'enrollment_id', 'user_id'])->on('academic_links');
            $table->unique(['id', 'enrollment_id']);
        });
        DB::statement('create unique index family_current_decision on family_authorizations(academic_link_id) where superseded_at is null');
        DB::statement("alter table family_authorizations add constraint family_rules check (
            user_id <> verified_by and method in ('dossier_presence','dossier_appel')
            and starts_at<review_at and review_at<=ends_at and jsonb_typeof(permissions)='array'
            and jsonb_array_length(permissions)>0 and permissions <@ '[\"documents\",\"resultats\",\"presences\"]'::jsonb
        )");
        Schema::create('family_documents', function (Blueprint $table): void {
            $table->uuid('family_authorization_id');
            $table->uuid('academic_document_id');
            $table->uuid('enrollment_id');
            $table->primary(['family_authorization_id', 'academic_document_id']);
            $table->foreign(['family_authorization_id', 'enrollment_id'], 'family_document_link')->references(['id', 'enrollment_id'])->on('family_authorizations');
            $table->foreign(['academic_document_id', 'enrollment_id'], 'family_document_enrollment')->references(['id', 'enrollment_id'])->on('academic_documents');
        });
    }

    public function down(): void
    {
        if (DB::table('family_authorizations')->exists() || DB::table('academic_links')->where('kind', 'famille')->exists()) {
            throw new RuntimeException('Préserver les demandes des familles. Utiliser une copie isolée.');
        }
        Schema::dropIfExists('family_documents');
        Schema::dropIfExists('family_authorizations');
    }
};
