<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teaching_assignments', function (Blueprint $table): void {
            $table->unique(['id', 'user_id'], 'teaching_person_key');
        });
        Schema::create('academic_results', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('academic_group_id');
            $table->uuid('enrollment_id');
            $table->string('subject', 80);
            $table->text('score');
            $table->uuid('author_assignment_id');
            $table->uuid('publisher_assignment_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->integer('revision')->default(1);
            $table->timestamps();
            $table->unique(['enrollment_id', 'subject'], 'single_sample_per_subject');
            $table->unique(['id', 'academic_group_id', 'subject'], 'academic_result_scope');
            $table->foreign(['enrollment_id', 'academic_group_id'], 'result_enrollment')->references(['id', 'academic_group_id'])->on('enrollments');
            foreach (['author', 'publisher'] as $acteur) {
                $table->foreign([$acteur.'_assignment_id', 'academic_group_id', 'subject'], 'result_'.$acteur)->references(['id', 'academic_group_id', 'subject'])->on('teaching_assignments');
            }
        });
        DB::statement('alter table academic_results add constraint result_publication check ((publisher_assignment_id is null)=(published_at is null))');
        Schema::create('result_corrections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('academic_result_id');
            $table->uuid('academic_group_id');
            $table->string('subject', 80);
            $table->integer('result_revision');
            $table->text('previous_score');
            $table->text('proposed_score');
            $table->text('reason');
            $table->string('status', 20)->default('attente');
            $table->uuid('author_assignment_id');
            $table->uuid('author_id');
            $table->uuid('reviewer_assignment_id')->nullable();
            $table->uuid('reviewer_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->foreign(['academic_result_id', 'academic_group_id', 'subject'], 'correction_result')->references(['id', 'academic_group_id', 'subject'])->on('academic_results');
            foreach (['author', 'reviewer'] as $acteur) {
                $table->foreign([$acteur.'_assignment_id', 'academic_group_id', 'subject'], 'correction_course_'.$acteur)->references(['id', 'academic_group_id', 'subject'])->on('teaching_assignments');
                $table->foreign([$acteur.'_assignment_id', $acteur.'_id'], 'correction_person_'.$acteur)->references(['id', 'user_id'])->on('teaching_assignments');
            }
        });
        DB::statement("create unique index result_pending_correction on result_corrections(academic_result_id) where status='attente'");
        DB::statement("alter table result_corrections add constraint correction_decision check (
            (status in ('attente','caduque') and reviewer_id is null and reviewer_assignment_id is null and reviewed_at is null)
            or (status in ('acceptee','refusee') and reviewer_id is not null and author_id<>reviewer_id and reviewer_assignment_id is not null and reviewed_at is not null)
        )");
    }

    public function down(): void
    {
        if (DB::table('academic_results')->exists()) {
            throw new RuntimeException('Préserver les résultats et leurs corrections. Restaurer une copie isolée.');
        }
        Schema::dropIfExists('result_corrections');
        Schema::dropIfExists('academic_results');
        Schema::table('teaching_assignments', fn (Blueprint $table) => $table->dropUnique('teaching_person_key'));
    }
};
