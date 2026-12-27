<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un lieu rangé dans la mauvaise école garde ses anciennes demandes quand il en change. Seules ces trois tables suivent :
     * les comptes, les invitations, les questions et les inscriptions continuent de refuser qu'un lieu change d'école.
     */
    private const DEMANDES = ['campus_section_proposals', 'program_proposals', 'campus_publication_proposals'];

    public function up(): void
    {
        foreach (self::DEMANDES as $demandes) {
            Schema::table($demandes, function (Blueprint $table): void {
                $table->dropForeign(['campus_id', 'institution_id']);
                $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->cascadeOnUpdate()->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::DEMANDES as $demandes) {
            Schema::table($demandes, function (Blueprint $table): void {
                $table->dropForeign(['campus_id', 'institution_id']);
                $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->restrictOnUpdate()->restrictOnDelete();
            });
        }
    }
};
