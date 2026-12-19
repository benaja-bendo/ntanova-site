<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_cases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->string('topic', 24);
            $table->foreignUuid('campus_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->foreignUuid('invitation_id')->nullable()->constrained('school_invitations')->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->string('queue', 20);
            $table->string('answer', 50)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
        DB::statement("alter table access_cases add constraint access_cases_authority check(
            topic in ('compte','telephone','correction','acces','depart','fermeture')
            and status in ('ouverte','transmise','repondue','retiree')
            and queue in ('assistance','acces','direction') and (queue <> 'direction' or (campus_id is not null and topic in ('acces','depart')))
            and (membership_id is null or invitation_id is null)
            and (topic in ('acces','depart') or (campus_id is null and membership_id is null and invitation_id is null))
            and (status='repondue')=(answer is not null)
        )");
        DB::statement("create unique index access_case_once on access_cases(user_id,topic,campus_id,membership_id,invitation_id)
            nulls not distinct where status in ('ouverte','transmise')");
    }

    public function down(): void
    {
        Schema::dropIfExists('access_cases');
    }
};
