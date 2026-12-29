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
            $table->string('department', 80)->nullable()->index();
            $table->string('registry_source', 32)->nullable()->index();
            $table->index(['publication', 'registry_source', 'department'], 'campuses_couverture_publique_idx');
        });

        // Renseigne le département (niveau 1) pour tous les sites déjà reliés à geo_divisions.
        DB::statement(<<<'SQL'
            with recursive ascendants as (
                select id as leaf_id, id, parent_id, level, name from geo_divisions
                union all
                select a.leaf_id, g.id, g.parent_id, g.level, g.name
                from ascendants a
                join geo_divisions g on g.id = a.parent_id
            )
            update campuses c
            set department = d.name
            from ascendants d
            where c.division_id = d.leaf_id
              and d.level = 1
              and c.department is null
            SQL);

        Schema::create('external_registry_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source', 32);
            $table->string('external_code', 64);
            $table->date('snapshot_date');
            $table->string('name', 200);
            $table->string('normalized_name', 200);
            $table->string('department', 80);
            $table->string('circonscription', 120)->nullable();
            $table->string('arrondissement', 120)->nullable();
            $table->string('quartier', 120)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('school_type', 40)->nullable();
            $table->string('zone', 40)->nullable();
            $table->jsonb('granted_cycles')->default('[]');
            $table->jsonb('functional_cycles')->default('[]');
            $table->string('source_url', 255)->nullable();
            $table->string('status', 32)->default('a_arbitrer');
            $table->foreignUuid('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->jsonb('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_code']);
            $table->index(['source', 'status']);
            $table->index(['source', 'department', 'normalized_name'], 'external_registry_recherche_idx');
        });

        Schema::create('campus_external_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignUuid('external_registry_entry_id')->constrained('external_registry_entries')->cascadeOnDelete();
            $table->string('source', 32);
            $table->string('external_code', 64);
            $table->string('match_type', 24);
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['campus_id', 'external_registry_entry_id']);
            $table->index(['source', 'external_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campus_external_links');
        Schema::dropIfExists('external_registry_entries');
        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropIndex('campuses_couverture_publique_idx');
            $table->dropColumn(['department', 'registry_source']);
        });
    }
};
