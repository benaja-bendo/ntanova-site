<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->unique(['id', 'academic_group_id'], 'enrollment_in_group');
        });
        Schema::create('teaching_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('academic_group_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('assigned_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->string('subject', 80);
            $table->jsonb('permissions');
            $table->timestamp('invitation_expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('revoked_at')->nullable();
            $table->integer('revision')->default(1);
            $table->timestamps();
            $table->unique(['id', 'academic_group_id', 'subject'], 'teaching_course_key');
            $table->index(['academic_group_id', 'subject']);
            $table->index(['user_id', 'ends_at']);
        });
        DB::statement("alter table teaching_assignments add constraint teaching_rules check (
            user_id<>assigned_by and starts_at<ends_at and invitation_expires_at<=ends_at
            and (accepted_at is null or accepted_at < invitation_expires_at)
            and jsonb_typeof(permissions)='array' and jsonb_array_length(permissions)>0
            and permissions <@ '[\"appel\",\"saisir\",\"publier\",\"corriger\",\"valider\"]'::jsonb
        )");
        Schema::create('attendance_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('teaching_assignment_id');
            $table->uuid('academic_group_id');
            $table->uuid('enrollment_id');
            $table->string('subject', 80);
            $table->date('lesson_on');
            $table->boolean('present');
            $table->timestamps();
            $table->foreign(['teaching_assignment_id', 'academic_group_id', 'subject'], 'attendance_course')->references(['id', 'academic_group_id', 'subject'])->on('teaching_assignments');
            $table->foreign(['enrollment_id', 'academic_group_id'], 'attendance_student')->references(['id', 'academic_group_id'])->on('enrollments');
            $table->unique(['enrollment_id', 'subject', 'lesson_on'], 'attendance_lesson');
        });
    }

    public function down(): void
    {
        if (DB::table('teaching_assignments')->exists()) {
            throw new RuntimeException('Préserver les affectations et les appels. Restaurer une copie isolée.');
        }
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('teaching_assignments');
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropUnique('enrollment_in_group'));
    }
};
