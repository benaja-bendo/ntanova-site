<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->habiliter(true);
        Schema::create('archive_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('academic_document_id');
            $table->uuid('enrollment_id');
            $table->uuid('academic_link_id');
            $table->uuid('user_id');
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->foreignUuid('granted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('granted_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->integer('revision')->default(1);
            $table->timestamps();
            $table->foreign(['academic_document_id', 'enrollment_id'], 'archive_document_scope')->references(['id', 'enrollment_id'])->on('academic_documents');
            $table->foreign(['academic_link_id', 'enrollment_id', 'user_id'], 'archive_student_scope')->references(['id', 'enrollment_id', 'user_id'])->on('academic_links');
            $table->index(['user_id', 'expires_at']);
            $table->index('academic_document_id');
        });
        DB::statement('alter table archive_grants add constraint archive_decision check(granted_by<>user_id and expires_at>granted_at)');
        Schema::create('archive_corrections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('archive_grant_id')->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->string('decision', 20)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignUuid('replacement_grant_id')->nullable()->constrained('archive_grants')->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement('create unique index archive_pending on archive_corrections(archive_grant_id) where decided_at is null');
        DB::statement("alter table archive_corrections add constraint archive_answer check (
            (decision is null and decided_at is null and decided_by is null and replacement_grant_id is null)
            or (decision is not null and decided_at is not null and decided_by is not null
             and ((decision in ('maintenu','contact') and replacement_grant_id is null)
               or (decision='remplace' and replacement_grant_id is not null and replacement_grant_id<>archive_grant_id)))
        )");
    }

    public function down(): void
    {
        if (DB::table('archive_grants')->exists()) {
            throw new RuntimeException('Préserver les autorisations et demandes. Utiliser une copie isolée.');
        }
        $this->habiliter(false);
        Schema::dropIfExists('archive_corrections');
        Schema::dropIfExists('archive_grants');
    }

    private function habiliter(bool $ajout): void
    {
        $droits = ['page.consulter', 'page.proposer', 'telephone.autoriser', 'dossier.preparer', 'dossier.decider', 'dossier.documents'];
        if ($ajout) {
            $droits[] = 'dossier.archives';
        }
        $liste = json_encode($droits, JSON_THROW_ON_ERROR);
        DB::statement('alter table school_functions drop constraint school_function_permissions');
        DB::statement("alter table school_functions add constraint school_function_permissions check (
            jsonb_typeof(permissions)='array' and permissions <@ '$liste'::jsonb
            and (not permissions @> '[\"page.proposer\"]'::jsonb or permissions @> '[\"page.consulter\"]'::jsonb)
        )");
    }
};
