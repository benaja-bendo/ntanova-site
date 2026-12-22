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
            $table->text('provenance_notes')->nullable()->after('profile_declared_on');
        });

        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->boolean('founder_exception')->default(false)->after('urgent');
            $table->timestamp('observed_at')->nullable()->after('published_at');
            $table->unsignedInteger('check_attempts')->default(0)->after('observed_at');
            $table->text('last_check_error')->nullable()->after('check_attempts');
        });

        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_status');
        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_independence');

        DB::statement(<<<'SQL'
            alter table campus_section_proposals
                add constraint campus_section_proposals_status check (
                    status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','echec','constatee','remplacee')
                    and section in (
                        'identite','localisation','enseignement','equipements','places_effectifs','mot_direction',
                        'photos','admissions','agrements','actualites','telephone'
                    )
                    and operation in ('enregistrer','retirer')
                    and (section <> 'telephone' or (operation = 'retirer' and urgent = true))
                    and (urgent = false or operation = 'retirer')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_section_proposals_independence check (
                    (
                        (founder_exception = false
                            and author_id <> decided_by and author_id <> published_by
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        or
                        (founder_exception = true and membership_id is null and confirmed_by is null)
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or published_by is not null)
                )
            SQL);

        Schema::create('campus_publication_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('campus_id');
            $table->uuid('institution_id');
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])
                ->on('campuses')->restrictOnUpdate()->restrictOnDelete();
            $table->integer('base_version');
            $table->integer('revision')->default(1);
            $table->string('status', 20);
            $table->boolean('founder_exception')->default(false);
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignUuid('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->string('source_origin', 40);
            $table->string('source_label', 200);
            $table->text('source_reference')->nullable();
            $table->date('source_date')->nullable();
            $table->string('scope_note', 300);
            $table->text('reason');
            $table->text('snapshot');
            $table->timestamps();

            $table->index(['campus_id', 'status']);
            $table->index(['status', 'id']);
        });

        DB::statement(<<<'SQL'
            alter table campus_publication_proposals
                add constraint campus_publication_proposals_status check (
                    status in ('preparee','acceptee','publiee','refusee','retiree','remplacee')
                    and source_origin in ('relais','fondateur','declaration_ecole','signalement','institutionnel')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_publication_proposals_independence check (
                    (founder_exception = true or (author_id <> decided_by and author_id <> published_by))
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','publiee') or decided_by is not null)
                    and (status <> 'publiee' or published_by is not null)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('campus_publication_proposals')->exists()
            || DB::table('campus_section_proposals')->where('founder_exception', true)->exists()
            || DB::table('campus_section_proposals')->whereIn('status', ['echec', 'constatee'])->exists()) {
            throw new LogicException('Des propositions D1 ou des constats de rubriques existent. Restaurer une sauvegarde avant retour.');
        }

        Schema::drop('campus_publication_proposals');

        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_status');
        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_independence');

        DB::statement(<<<'SQL'
            alter table campus_section_proposals
                add constraint campus_section_proposals_status check (
                    status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','remplacee')
                    and section in (
                        'identite','localisation','enseignement','equipements','places_effectifs','mot_direction',
                        'photos','admissions','agrements','actualites','telephone'
                    )
                    and operation in ('enregistrer','retirer')
                    and (section <> 'telephone' or (operation = 'retirer' and urgent = true))
                    and (urgent = false or operation = 'retirer')
                    and revision > 0 and base_version >= 0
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

        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->dropColumn(['founder_exception', 'observed_at', 'check_attempts', 'last_check_error']);
        });

        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropColumn('provenance_notes');
        });
    }
};
