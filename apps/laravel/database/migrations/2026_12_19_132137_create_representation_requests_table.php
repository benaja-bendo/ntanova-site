<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_invitations', function (Blueprint $table) {
            $table->foreignUuid('recipient_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('representation_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('school_report_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('role');
            $table->string('status')->default('envoyee');
            $table->text('dialogue');
            $table->integer('revision')->default(1);
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('verification_channel')->nullable();
            $table->date('verified_on')->nullable();
            $table->text('verification_note')->nullable();
            $table->foreignUuid('school_invitation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['campus_id', 'status']);
        });
        DB::statement("alter table representation_requests
            add constraint representation_requests_role check (role in ('gestionnaire_de_page','directeur')),
            add constraint representation_requests_state check (status in ('envoyee','precision','acceptee','refusee','retiree')),
            add constraint representation_requests_independent check (decided_by <> user_id),
            add constraint representation_requests_verified check (
                (status='acceptee') = (school_invitation_id is not null)
                and (status not in ('acceptee','refusee') or (decided_at is not null and decided_by is not null))
                and (status <> 'acceptee' or (verification_channel is not null and verification_channel in ('appel','sur_place') and verified_on is not null and verification_note is not null))
            )");
        DB::statement("create unique index representation_requests_one_request on representation_requests(user_id,campus_id,role) where status in ('envoyee','precision')");
    }

    public function down(): void
    {
        if (DB::table('representation_requests')->exists() || DB::table('school_invitations')->whereNotNull('recipient_id')->exists()) {
            throw new RuntimeException('Préserver les demandes et leurs destinataires. Restaurer la copie précédente.');
        }
        Schema::drop('representation_requests');
        Schema::table('school_invitations', fn (Blueprint $table) => $table->dropConstrainedForeignId('recipient_id'));
    }
};
