<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ces lignes reprennent les montants publiés sur Astro, sans fabriquer de mandat Laravel.
        Schema::create('campus_fees', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('campus_id');
            $table->string('cycle', 32);
            $table->uuid('program_id')->nullable();
            $table->foreign(['campus_id', 'cycle'])->references(['campus_id', 'cycle'])->on('campus_cycles')->restrictOnDelete();
            $table->foreign(['campus_id', 'cycle', 'program_id'])->references(['campus_id', 'cycle', 'id'])->on('campus_programs')->restrictOnDelete();
            $table->string('level_label')->nullable();
            $table->integer('minimum');
            $table->integer('maximum')->nullable();
            $table->string('period');
            $table->string('period_detail')->nullable();
            $table->smallInteger('billed_months')->nullable();
            $table->integer('registration')->nullable();
            $table->integer('re_registration')->nullable();
            $table->integer('canteen')->nullable();
            $table->string('canteen_period')->nullable();
            $table->string('school_year', 30)->nullable();
            $table->date('declared_on');
            $table->date('confirmed_on');
            $table->text('note')->nullable();
            $table->string('evidence')->default('declaration');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->index(['campus_id', 'cycle', 'program_id']);
        });
        DB::statement("alter table campus_fees add constraint campus_fees_valides check (
            minimum >= 0 and maximum >= minimum
            and period in ('mois','trimestre','annee','autre') and (period = 'autre') = (period_detail is not null)
            and billed_months between 1 and 12 and (billed_months is null or period = 'mois')
            and registration >= 0 and re_registration >= 0 and canteen >= 0
            and (canteen is null) = (canteen_period is null) and canteen_period in ('jour','mois','trimestre','annee')
            and confirmed_on >= declared_on
        )");

        Schema::create('campus_media', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('campus_id')->nullable()->constrained('campuses')->restrictOnDelete();
            $table->foreignUuid('institution_id')->nullable()->constrained('institutions')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('subject')->nullable();
            $table->string('source')->nullable();
            $table->string('public_code', 80)->unique();
            $table->text('storage_path');
            $table->text('thumb_path')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('thumb_sha256', 64)->nullable();
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->text('caption')->nullable();
            $table->text('alt_text')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->index(['campus_id', 'kind', 'sort_order']);
        });
        DB::statement("alter table campus_media add constraint campus_media_rattachement check (
            (institution_id is null) <> (campus_id is null)
            and kind in ('logo','cover','gallery','signboard') and (kind = 'logo') = (institution_id is not null)
            and width > 0 and height > 0 and public_code ~ '^[a-z0-9]+(-[a-z0-9]+)*$'
        )");
        DB::statement("create unique index campus_media_logo on campus_media (institution_id) where kind = 'logo' and retired_at is null");
        DB::statement("create unique index campus_media_couverture on campus_media (campus_id, kind) where kind in ('cover','signboard') and retired_at is null");
    }

    public function down(): void
    {
        if (DB::table('campus_fees')->exists() || DB::table('campus_media')->exists()) {
            throw new LogicException('Des tarifs ou médias existent. Restaurer une sauvegarde vérifiée avant tout retour.');
        }
        Schema::drop('campus_media');
        Schema::drop('campus_fees');
    }
};
