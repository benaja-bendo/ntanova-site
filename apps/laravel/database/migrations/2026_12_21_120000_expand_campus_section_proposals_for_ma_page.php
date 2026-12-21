<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->boolean('urgent')->default(false)->after('status');
            $table->text('urgent_reason')->nullable()->after('urgent');
            $table->index(['urgent', 'status', 'id']);
        });

        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_status');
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
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('campus_section_proposals')->where('urgent', true)
            ->orWhereNotIn('section', ['photos', 'admissions', 'agrements', 'actualites'])->exists()) {
            throw new LogicException('Des propositions étendues existent. Restaurer une sauvegarde avant retour.');
        }
        DB::statement('alter table campus_section_proposals drop constraint campus_section_proposals_status');
        DB::statement(<<<'SQL'
            alter table campus_section_proposals
                add constraint campus_section_proposals_status check (
                    status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','remplacee')
                    and section in ('photos','admissions','agrements','actualites')
                    and operation in ('enregistrer','retirer')
                    and revision > 0 and base_version >= 0
                )
            SQL);
        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->dropIndex(['urgent', 'status', 'id']);
            $table->dropColumn(['urgent', 'urgent_reason']);
        });
    }
};
