<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Le fondateur habilité publie seul, avec sa source, une formation d'école sans compte. */
    public function up(): void
    {
        Schema::table('program_proposals', function (Blueprint $table): void {
            $table->boolean('founder_exception')->default(false);
        });
        $this->retirerLesRegles();
        DB::statement(<<<'SQL'
            alter table program_proposals
                add constraint program_proposals_source check (
                    (membership_id is null or (missing is null and founder_exception = false))
                    and (membership_id is not null or missing is not null or founder_exception = true)
                    and (membership_id is null) = (membership_revision is null)
                    and (membership_id is null) = (confirmed_by is null)
                    and (membership_id is null) = (evidence is not null)
                    and (proposed_at is null) = (payload is null)
                    and (status in ('preparee','contactee','recue','retiree','remplacee') or proposed_at is not null)
                ),
                add constraint program_proposals_independence check (
                    (
                        (founder_exception = false
                            and author_id <> decided_by and author_id <> published_by
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        or
                        (founder_exception = true and author_id = decided_by and author_id = published_by)
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or (published_by is not null and program_id is not null))
                    and (status <> 'constatee' or observed_at is not null)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('program_proposals')->where('founder_exception', true)->exists()) {
            throw new LogicException('Des formations publiées par le fondateur seul existent. Restaurer une sauvegarde avant tout retour.');
        }
        $this->retirerLesRegles();
        DB::statement(<<<'SQL'
            alter table program_proposals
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
        Schema::table('program_proposals', function (Blueprint $table): void {
            $table->dropColumn('founder_exception');
        });
    }

    private function retirerLesRegles(): void
    {
        DB::statement('alter table program_proposals drop constraint program_proposals_source');
        DB::statement('alter table program_proposals drop constraint program_proposals_independence');
    }
};
