<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_memberships', function (Blueprint $table): void {
            $table->boolean('can_answer_enquiries')->default(false)->after('can_authorize_public_phone');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('dialogue_blocked_at')->nullable();
            $table->string('dialogue_blocked_reason', 240)->nullable();
            $table->foreignUuid('dialogue_blocked_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('school_enquiries', function (Blueprint $table): void {
            $table->foreignUuid('program_id')->nullable()->after('campus_id')->constrained('campus_programs')->nullOnDelete();
            $table->string('context_label', 160)->nullable()->after('topic');
            $table->timestamp('closed_at')->nullable()->after('withdrawn_at');
            $table->foreignUuid('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('abuse_reported_at')->nullable()->after('closed_by');
            $table->string('abuse_reason', 240)->nullable()->after('abuse_reported_at');
            $table->foreignUuid('abuse_reported_by')->nullable()->after('abuse_reason')->constrained('users')->nullOnDelete();
        });

        Schema::create('school_enquiry_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('enquiry_id')->constrained('school_enquiries')->restrictOnDelete();
            $table->string('sender_side', 16);
            $table->foreignUuid('sender_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['enquiry_id', 'created_at']);
        });

        DB::statement("alter table school_enquiry_messages add constraint school_enquiry_messages_side_check check (
            (sender_side = 'visiteur' and membership_id is null) or
            (sender_side = 'ecole' and membership_id is not null)
        )");

        $this->definirPermissionsFonctions(true);
    }

    public function down(): void
    {
        $this->definirPermissionsFonctions(false);
        Schema::dropIfExists('school_enquiry_messages');

        Schema::table('school_enquiries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('abuse_reported_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropConstrainedForeignId('program_id');
            $table->dropColumn(['context_label', 'closed_at', 'abuse_reported_at', 'abuse_reason']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('dialogue_blocked_by');
            $table->dropColumn(['dialogue_blocked_at', 'dialogue_blocked_reason']);
        });

        Schema::table('school_memberships', function (Blueprint $table): void {
            $table->dropColumn('can_answer_enquiries');
        });
    }

    private function definirPermissionsFonctions(bool $avecQuestions): void
    {
        $droits = [
            'page.consulter', 'page.proposer', 'telephone.autoriser',
            'dossier.preparer', 'dossier.decider', 'dossier.documents', 'dossier.archives',
        ];
        if ($avecQuestions) {
            $droits[] = 'questions.repondre';
        }
        $liste = json_encode($droits, JSON_THROW_ON_ERROR);
        DB::statement('alter table school_functions drop constraint school_function_permissions');
        DB::statement("alter table school_functions add constraint school_function_permissions check (
            jsonb_typeof(permissions)='array' and permissions <@ '$liste'::jsonb
            and (not permissions @> '[\"page.proposer\"]'::jsonb or permissions @> '[\"page.consulter\"]'::jsonb)
        )");
    }
};
