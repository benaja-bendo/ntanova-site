<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Garder les horaires en ligne à l'envoi, et ne réserver l'unicité qu'aux demandes encore à décider ou à publier. */
    public function up(): void
    {
        Schema::table('page_proposals', fn (Blueprint $table) => $table->jsonb('shifts_before')->nullable());
        DB::statement("update page_proposals p set shifts_before = c.shifts from campuses c
            where c.id = p.campus_id and c.page_version = p.base_version and p.status in ('envoyee','precision','acceptee')");
        DB::statement('drop index page_proposals_one_open');
        DB::statement("create unique index page_proposals_one_open on page_proposals(campus_id) where status in ('envoyee','precision','acceptee')");
    }

    public function down(): void
    {
        $doublons = DB::table('page_proposals')->whereIn('status', ['envoyee', 'precision', 'acceptee', 'diffusee', 'echec'])
            ->groupBy('campus_id')->havingRaw('count(*) > 1')->exists();
        if ($doublons) {
            throw new LogicException('Des demandes d’horaires se suivent sur un même site. Restaurer une sauvegarde avant retour.');
        }
        DB::statement('drop index page_proposals_one_open');
        DB::statement("create unique index page_proposals_one_open on page_proposals(campus_id) where status in ('envoyee','precision','acceptee','diffusee','echec')");
        Schema::table('page_proposals', fn (Blueprint $table) => $table->dropColumn('shifts_before'));
    }
};
