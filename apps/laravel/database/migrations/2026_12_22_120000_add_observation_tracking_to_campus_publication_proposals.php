<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campus_publication_proposals', function (Blueprint $table): void {
            $table->timestamp('observed_at')->nullable()->after('published_at');
            $table->unsignedInteger('check_attempts')->default(0)->after('observed_at');
            $table->text('last_check_error')->nullable()->after('check_attempts');
        });

        DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_status');
        DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_independence');

        DB::statement(<<<'SQL'
            alter table campus_publication_proposals
                add constraint campus_publication_proposals_status check (
                    status in ('preparee','acceptee','publiee','echec','constatee','refusee','retiree','remplacee')
                    and source_origin in ('relais','fondateur','declaration_ecole','signalement','institutionnel')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_publication_proposals_independence check (
                    (founder_exception = true or (author_id <> decided_by and author_id <> published_by))
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','publiee','echec','constatee') or decided_by is not null)
                    and (status not in ('publiee','echec','constatee') or published_by is not null)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('campus_publication_proposals')->whereIn('status', ['echec', 'constatee'])->exists()) {
            throw new LogicException('Des constats de première publication existent. Restaurer une sauvegarde avant retour.');
        }

        DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_status');
        DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_independence');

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

        Schema::table('campus_publication_proposals', function (Blueprint $table): void {
            $table->dropColumn(['observed_at', 'check_attempts', 'last_check_error']);
        });
    }
};
