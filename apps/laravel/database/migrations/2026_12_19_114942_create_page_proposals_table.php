<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table) {
            $table->jsonb('shifts')->default('[]');
            $table->integer('page_version')->default(0);
        });

        Schema::create('page_proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('institution_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->integer('base_version');
            $table->integer('revision')->default(1);
            $table->jsonb('shifts');
            $table->jsonb('dialogue')->default('[]');
            $table->string('status')->default('envoyee');
            $table->timestamps();
            $table->index(['campus_id', 'created_at']);
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->restrictOnUpdate();
        });
        DB::statement("alter table page_proposals
            add constraint page_proposals_status check (status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','echec','constatee','remplacee')),
            add constraint page_proposals_independence check (author_id <> decided_by),
            add constraint page_proposals_shifts check (jsonb_typeof(shifts) = 'array' and jsonb_array_length(shifts) between 1 and 4 and shifts <@ '[\"matin\",\"apres_midi\",\"journee\",\"soir\"]'::jsonb)");
        DB::statement("create unique index page_proposals_one_open on page_proposals(campus_id) where status in ('envoyee','precision','acceptee','diffusee','echec')");
    }

    public function down(): void
    {
        if (DB::table('page_proposals')->exists()) {
            throw new RuntimeException('Préserver les propositions déjà transmises. Restaurer la copie précédente.');
        }
        Schema::drop('page_proposals');
        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn(['shifts', 'page_version']));
    }
};
