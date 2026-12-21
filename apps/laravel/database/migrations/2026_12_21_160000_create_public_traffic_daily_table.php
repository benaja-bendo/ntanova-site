<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_traffic_daily', function (Blueprint $table): void {
            // Compteurs agrégés quotidiens sans cookie, sans IP et sans donnée personnelle.
            $table->date('day');
            $table->string('event_type', 32);
            $table->foreignUuid('campus_id')->nullable()->constrained('campuses')->cascadeOnDelete();
            $table->string('scope_key', 64);
            $table->unsignedInteger('hits');
            $table->timestamp('updated_at');

            $table->primary(['day', 'event_type', 'scope_key']);
            $table->index(['event_type', 'day']);
            $table->index(['campus_id', 'day']);
        });

        DB::statement(<<<'SQL'
            alter table public_traffic_daily
                add constraint public_traffic_daily_valide check (
                    event_type in (
                        'visite_accueil', 'visite_annuaire', 'recherche', 'visite_carte',
                        'visite_fiche', 'visite_lieu', 'visite_orienter', 'visite_pour_ecoles',
                        'visite_editoriale', 'partage_fiche', 'clic_contact'
                    )
                    and hits > 0
                    and (
                        (campus_id is null and scope_key = '')
                        or (campus_id is not null and scope_key = campus_id::text)
                    )
                    and (
                        event_type not in ('visite_fiche', 'partage_fiche', 'clic_contact')
                        or campus_id is not null
                    )
                )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('public_traffic_daily');
    }
};
