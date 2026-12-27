<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Une note retirée perd son chiffre : il ne reste, chiffré, que dans la demande de retrait. La vraie note peut alors suivre. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_results', function (Blueprint $table): void {
            $table->text('score')->nullable()->change();
            $table->timestamp('withdrawn_at')->nullable();
            $table->dropUnique('single_sample_per_subject');
        });
        DB::statement('create unique index single_sample_per_subject on academic_results(enrollment_id, academic_group_id, subject) where withdrawn_at is null');
        DB::statement('alter table academic_results add constraint result_withdrawal check (
            (withdrawn_at is null)=(score is not null) and (withdrawn_at is null or published_at is not null))');
        Schema::table('result_corrections', function (Blueprint $table): void {
            $table->string('kind', 10)->default('note');
            $table->text('proposed_score')->nullable()->change();
        });
        DB::statement("alter table result_corrections add constraint correction_kind check (
            kind in ('note','retrait') and (kind='retrait')=(proposed_score is null))");
    }

    public function down(): void
    {
        if (DB::table('academic_results')->whereNotNull('withdrawn_at')->exists() || DB::table('result_corrections')->where('kind', 'retrait')->exists()) {
            throw new RuntimeException('Des notes ont été retirées, ou leur retrait demandé : revenir en arrière perdrait cette trace.');
        }
        DB::statement('alter table result_corrections drop constraint correction_kind');
        Schema::table('result_corrections', function (Blueprint $table): void {
            $table->dropColumn('kind');
            $table->text('proposed_score')->nullable(false)->change();
        });
        DB::statement('alter table academic_results drop constraint result_withdrawal');
        DB::statement('drop index single_sample_per_subject');
        Schema::table('academic_results', function (Blueprint $table): void {
            $table->dropColumn('withdrawn_at');
            $table->text('score')->nullable(false)->change();
            $table->unique(['enrollment_id', 'academic_group_id', 'subject'], 'single_sample_per_subject');
        });
    }
};
