<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->string('publication_mode', 24)->default('direct');
            $table->jsonb('page_options')->nullable();
        });

        DB::statement("alter table campuses add constraint campuses_publication_mode check (publication_mode in ('direct', 'relecture'))");

        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->boolean('direct_publication')->default(false)->after('founder_exception');
        });

        Schema::table('program_proposals', function (Blueprint $table): void {
            $table->boolean('direct_publication')->default(false)->after('founder_exception');
        });

        Schema::table('publication_agreements', function (Blueprint $table): void {
            $table->boolean('direct_publication')->default(false);
        });

        $this->poserLesReglesDirectes(true);
    }

    public function down(): void
    {
        $this->poserLesReglesDirectes(false);

        Schema::table('publication_agreements', function (Blueprint $table): void {
            $table->dropColumn('direct_publication');
        });

        Schema::table('program_proposals', function (Blueprint $table): void {
            $table->dropColumn('direct_publication');
        });

        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->dropColumn('direct_publication');
        });

        DB::statement('alter table campuses drop constraint campuses_publication_mode');

        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropColumn(['publication_mode', 'page_options']);
        });
    }

    private function poserLesReglesDirectes(bool $direct): void
    {
        $directSection = $direct ? 'or (direct_publication = true and author_id = decided_by and author_id = published_by)' : '';
        $directProgrammeSource = $direct ? 'or direct_publication = true' : '';
        $directAccord = $direct ? 'or (direct_publication = true and author_id = verified_by and author_id = published_by)' : '';
        $directAccordNtanova = $direct ? "or (source = 'ntanova' and direct_publication = true and membership_id is null and confirmed_at is null and membership_revision is null)" : '';

        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_independence');
        DB::statement(<<<SQL
            alter table campus_section_proposals
                add constraint campus_section_proposals_independence check (
                    (
                        (founder_exception = false
                            and author_id <> decided_by and author_id <> published_by
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        or
                        (founder_exception = true and membership_id is null and confirmed_by is null)
                        or (confirmation_due_at is not null and confirmed_by is not null
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        {$directSection}
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or published_by is not null)
                )
            SQL);

        DB::statement('alter table program_proposals drop constraint program_proposals_source');
        DB::statement('alter table program_proposals drop constraint program_proposals_independence');
        DB::statement(<<<SQL
            alter table program_proposals
                add constraint program_proposals_source check (
                    (membership_id is null or (missing is null and founder_exception = false) or confirmation_due_at is not null {$directProgrammeSource})
                    and (membership_id is not null or missing is not null or founder_exception = true or confirmation_due_at is not null {$directProgrammeSource})
                    and (membership_id is null) = (membership_revision is null)
                    and (membership_id is null) = (confirmed_by is null)
                    and (
                        (confirmation_due_at is null and ((membership_id is null) = (evidence is not null) {$directProgrammeSource}))
                        or (confirmation_due_at is not null and evidence is not null)
                    )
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
                        or (confirmation_due_at is not null and confirmed_by is not null
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        {$directSection}
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or (published_by is not null and program_id is not null))
                    and (status <> 'constatee' or observed_at is not null)
                )
            SQL);

        DB::statement('alter table publication_agreements drop constraint valid_agreement');
        DB::statement(<<<SQL
            alter table publication_agreements add constraint valid_agreement check (
                section in ('telephone','frais') and edition > 0 and revision > 0
                and status in ('soumis','verifie','refuse','diffuse','echec','constate','retire','remplace')
                and (
                    (source = 'espace_ecole' and membership_id is not null and membership_revision is not null
                        and evidence is null and confirmed_at is null
                        and (
                            ((verified_by is null or author_id <> verified_by) and (published_by is null or author_id <> published_by))
                            {$directAccord}
                        ))
                    or
                    (source = 'ntanova' and evidence is not null and status not in ('soumis','refuse')
                        and (membership_id is null) = (confirmed_at is null)
                        and (membership_id is null) = (membership_revision is null))
                    {$directAccordNtanova}
                )
                and (status not in ('verifie','diffuse','echec','constate') or (verified_at is not null and verified_by is not null))
                and (status not in ('diffuse','echec','constate') or (published_at is not null and published_by is not null))
                and (status <> 'constate' or observed_at is not null)
                and ((status in ('retire','remplace','refuse')) = (closed_at is not null and closed_by is not null))
            )
            SQL);
    }
};
