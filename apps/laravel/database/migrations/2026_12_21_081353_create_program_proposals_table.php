<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();
            $table->uuid('campus_id');
            $table->uuid('institution_id');
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])
                ->on('campuses')->restrictOnUpdate()->restrictOnDelete();
            $table->foreignUuid('program_id')->nullable()->constrained('campus_programs')->restrictOnDelete();
            $table->string('session_code', 80)->nullable();
            $table->string('operation', 24);
            $table->integer('base_version');
            $table->integer('base_revision')->nullable();
            $table->integer('revision')->default(1);
            $table->string('status', 20);
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->integer('membership_revision')->nullable();
            $table->integer('function_revision')->nullable();
            $table->string('missing', 24)->nullable();
            $table->text('evidence')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->text('payload')->nullable();
            $table->text('dialogue')->nullable();
            $table->timestamp('proposed_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignUuid('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('observed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['campus_id', 'id']);
            $table->index(['program_id', 'status']);
        });

        DB::statement(<<<'SQL'
            alter table program_proposals
                add constraint program_proposals_status check (
                    status in ('preparee','contactee','recue','envoyee','precision','acceptee','refusee','retiree','diffusee','echec','constatee','remplacee')
                    and operation in ('creer','corriger','retirer','ajouter_groupe','modifier_groupe','retirer_groupe')
                    and revision > 0 and base_version >= 0
                    and (operation = 'creer') = (base_revision is null)
                    and (program_id is not null or operation = 'creer')
                    and (session_code is not null) = (operation in ('modifier_groupe','retirer_groupe'))
                ),
                add constraint program_proposals_source check (
                    (membership_id is null) = (missing is not null)
                    and (membership_id is null) = (membership_revision is null)
                    and (membership_id is null) = (confirmed_by is null)
                    and (missing is null) = (evidence is null)
                    and (proposed_at is null) = (payload is null)
                    and (status in ('preparee','contactee','recue','retiree','remplacee') or proposed_at is not null)
                ),
                add constraint program_proposals_independence check (
                    author_id <> decided_by and author_id <> published_by
                    and confirmed_by <> decided_by and confirmed_by <> published_by
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or (published_by is not null and program_id is not null))
                    and (status <> 'constatee' or observed_at is not null)
                )
            SQL);
        DB::statement("create unique index program_gap_en_cours on program_proposals (campus_id, program_id, missing, session_code) nulls not distinct
            where missing is not null and status in ('preparee','contactee','recue','envoyee','precision','acceptee')");
    }

    public function down(): void
    {
        if (DB::table('program_proposals')->exists()) {
            throw new LogicException('Préserver les demandes et corrections avant tout retour de schéma.');
        }
        Schema::drop('program_proposals');
    }
};
