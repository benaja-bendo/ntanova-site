<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Une inscription peut changer de classe : ses notes et ses appels restent attachés à la classe où ils ont été faits. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_groups', function (Blueprint $table): void {
            $table->foreignUuid('enrollment_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('academic_group_id')->constrained()->restrictOnDelete();
            $table->primary(['enrollment_id', 'academic_group_id']);
        });
        DB::statement('insert into enrollment_groups (enrollment_id, academic_group_id) select id, academic_group_id from enrollments');
        // La base tient elle-même la liste des classes d'une inscription : aucun geste ne peut l'oublier.
        DB::unprepared(<<<'SQL'
            create or replace function keep_enrollment_group() returns trigger
            language plpgsql
            as $$
            begin
                insert into enrollment_groups (enrollment_id, academic_group_id)
                values (new.id, new.academic_group_id) on conflict do nothing;

                return null;
            end;
            $$
            SQL);
        DB::unprepared('create trigger enrollment_group_kept after insert or update of academic_group_id on enrollments for each row execute function keep_enrollment_group()');
        $this->rattacher('enrollment_groups', 'enrollment_id');
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropUnique('attendance_lesson');
            $table->unique(['enrollment_id', 'academic_group_id', 'subject', 'lesson_on'], 'attendance_lesson');
        });
        Schema::table('academic_results', function (Blueprint $table): void {
            $table->dropUnique('single_sample_per_subject');
            $table->unique(['enrollment_id', 'academic_group_id', 'subject'], 'single_sample_per_subject');
        });
    }

    public function down(): void
    {
        if (DB::table('enrollment_groups')->join('enrollments', 'enrollments.id', '=', 'enrollment_groups.enrollment_id')
            ->whereColumn('enrollment_groups.academic_group_id', '!=', 'enrollments.academic_group_id')->exists()) {
            throw new RuntimeException('Des élèves ont changé de classe : revenir en arrière perdrait la classe de leurs notes.');
        }
        Schema::table('academic_results', function (Blueprint $table): void {
            $table->dropUnique('single_sample_per_subject');
            $table->unique(['enrollment_id', 'subject'], 'single_sample_per_subject');
        });
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropUnique('attendance_lesson');
            $table->unique(['enrollment_id', 'subject', 'lesson_on'], 'attendance_lesson');
        });
        $this->rattacher('enrollments', 'id');
        DB::unprepared('drop trigger enrollment_group_kept on enrollments');
        DB::unprepared('drop function keep_enrollment_group()');
        Schema::drop('enrollment_groups');
    }

    private function rattacher(string $table, string $inscription): void
    {
        foreach (['attendance_records' => 'attendance_student', 'academic_results' => 'result_enrollment'] as $enfant => $contrainte) {
            Schema::table($enfant, function (Blueprint $colonnes) use ($table, $inscription, $contrainte): void {
                $colonnes->dropForeign($contrainte);
                $colonnes->foreign(['enrollment_id', 'academic_group_id'], $contrainte)->references([$inscription, 'academic_group_id'])->on($table);
            });
        }
    }
};
