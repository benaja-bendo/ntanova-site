<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campus_section_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('campus_id');
            $table->uuid('institution_id');
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])
                ->on('campuses')->restrictOnUpdate()->restrictOnDelete();
            $table->string('section', 24);
            $table->string('operation', 24);
            $table->string('target_key', 120)->nullable();
            $table->integer('base_version');
            $table->integer('revision')->default(1);
            $table->string('status', 20);
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->integer('membership_revision')->nullable();
            $table->integer('function_revision')->nullable();
            $table->text('payload');
            $table->text('evidence')->nullable();
            $table->text('dialogue')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignUuid('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['campus_id', 'section', 'id']);
            $table->index(['campus_id', 'status']);
        });

        DB::statement(<<<'SQL'
            alter table campus_section_proposals
                add constraint campus_section_proposals_status check (
                    status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','remplacee')
                    and section in ('photos','admissions','agrements','actualites')
                    and operation in ('enregistrer','retirer')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_section_proposals_source check (
                    (membership_id is null) = (membership_revision is null)
                    and (membership_id is null) = (confirmed_by is null)
                ),
                add constraint campus_section_proposals_independence check (
                    author_id <> decided_by and author_id <> published_by
                    and confirmed_by <> decided_by and confirmed_by <> published_by
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee') or decided_by is not null)
                    and (status <> 'diffusee' or published_by is not null)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('campus_section_proposals')->exists()) {
            throw new LogicException('Préserver les propositions de rubriques avant tout retour de schéma.');
        }
        Schema::drop('campus_section_proposals');
    }
};
