<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_enquiries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->uuid('institution_id');
            $table->uuid('campus_id');
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])
                ->on('campuses')->restrictOnUpdate()->restrictOnDelete();
            $table->text('destination');
            $table->timestamp('consented_at');
            $table->string('topic', 24)->default('autre');
            $table->text('question');
            $table->text('answer')->nullable();
            $table->foreignUuid('answer_membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'request_id']);
            $table->index(['user_id', 'id']);
            $table->index(['institution_id', 'campus_id', 'id']);
        });
        DB::statement('alter table school_enquiries add constraint school_enquiries_answer_complete check (
            (answered_at is null) = (answer is null) and (answer is null) = (answer_membership_id is null))');
    }

    public function down(): void
    {
        if (DB::table('school_enquiries')->exists()) {
            throw new LogicException('Préserver les échanges avant tout retour de schéma.');
        }
        Schema::drop('school_enquiries');
    }
};
