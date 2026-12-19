<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->permissions(['dossier.preparer', 'dossier.decider', 'dossier.documents']);
        Schema::create('student_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('institution_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->text('alias');
            $table->timestamps();
            $table->unique(['id', 'institution_id']);
            $table->unique(['institution_id', 'reference']);
        });
        Schema::create('academic_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->string('school_year', 9);
            $table->string('program', 100);
            $table->string('label', 60);
            $table->timestamps();
            $table->unique(['id', 'campus_id', 'school_year']);
            $table->unique(['campus_id', 'school_year', 'program', 'label'], 'academic_group_scope');
        });
        Schema::create('enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('institution_id');
            $table->uuid('campus_id');
            $table->uuid('student_record_id');
            $table->uuid('academic_group_id');
            $table->string('school_year', 9);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignUuid('prepared_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['student_record_id', 'academic_group_id']);
            $table->unique(['id', 'campus_id', 'school_year']);
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses');
            $table->foreign(['student_record_id', 'institution_id'])->references(['id', 'institution_id'])->on('student_records');
            $table->foreign(['academic_group_id', 'campus_id', 'school_year'], 'enrollment_group_scope')->references(['id', 'campus_id', 'school_year'])->on('academic_groups');
        });
        DB::statement('alter table enrollments add constraint enrollment_period check (starts_at < ends_at)');
        Schema::create('academic_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('status', 20)->index();
            $table->string('school_year', 9);
            $table->text('reference');
            $table->string('request_key', 64);
            $table->uuid('enrollment_id')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->string('method', 24)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->text('dialogue');
            $table->integer('revision')->default(1);
            $table->timestamps();
            $table->foreign(['enrollment_id', 'campus_id', 'school_year'], 'verified_enrollment_scope')->references(['id', 'campus_id', 'school_year'])->on('enrollments');
            $table->unique(['id', 'enrollment_id', 'user_id']);
            $table->index(['user_id', 'kind']);
        });
        DB::statement("alter table academic_links add constraint academic_link_states check (
           kind in ('etudiant','famille') and status in ('demande','precision','invitation','actif','refuse','retire','suspendu','termine')
           and (verified_by is null or verified_by <> user_id)
           and (status not in ('invitation','actif','suspendu') or
               (enrollment_id is not null and verified_by is not null and membership_id is not null and verified_at is not null and method in ('dossier_presence','dossier_appel') and method is not null))
           and (status not in ('actif','suspendu') or (accepted_at is not null and revoked_at is null))
        )");
        DB::statement("create unique index academic_same_request on academic_links(user_id,campus_id,school_year,kind,request_key) where status in ('demande','precision','invitation','actif','suspendu')");
        DB::statement("create unique index student_per_enrollment on academic_links(enrollment_id) where kind='etudiant' and status in ('invitation','actif','suspendu')");
        Schema::create('academic_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('enrollment_id')->constrained()->restrictOnDelete();
            $table->string('title', 100);
            $table->text('body');
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'enrollment_id']);
        });
    }

    public function down(): void
    {
        foreach (['academic_documents', 'academic_links', 'enrollments', 'academic_groups', 'student_records'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Des dossiers scolaires sont présents. Restaurer une copie isolée pour revenir en arrière.');
            }
        }
        $this->permissions([]);
        foreach (['academic_documents', 'academic_links', 'enrollments', 'academic_groups', 'student_records'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** @param list<string> $extra */
    private function permissions(array $extra): void
    {
        $liste = json_encode(['page.consulter', 'page.proposer', 'telephone.autoriser', ...$extra], JSON_THROW_ON_ERROR);
        DB::statement('alter table school_functions drop constraint school_function_permissions');
        DB::statement("alter table school_functions add constraint school_function_permissions check (
                    jsonb_typeof(permissions)='array' and permissions <@ '$liste'::jsonb
                    and (not permissions @> '[\"page.proposer\"]'::jsonb or permissions @> '[\"page.consulter\"]'::jsonb)
                )");
    }
};
