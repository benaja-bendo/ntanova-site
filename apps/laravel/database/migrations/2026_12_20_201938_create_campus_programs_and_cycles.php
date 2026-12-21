<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('education_domains', function (Blueprint $table): void {
            $table->smallInteger('id');
            $table->primary('id');
            $table->string('slug')->unique();
            $table->string('name', 80);
            $table->smallInteger('parent_id')->nullable();
            $table->smallInteger('sort_order')->default(100);
            $table->foreign('parent_id')->references('id')->on('education_domains')->restrictOnDelete();
        });

        Schema::create('campus_cycles', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('campus_id')->constrained('campuses')->restrictOnDelete();
            $table->string('cycle', 32);
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['campus_id', 'cycle']);
        });
        DB::statement("alter table campus_cycles add constraint campus_cycles_connus
            check (cycle in ('creche','maternelle','primaire','college','lycee','technique','superieur','autre_formation'))");

        Schema::create('campus_programs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('campus_id');
            $table->string('cycle', 32);
            $table->foreign(['campus_id', 'cycle'])->references(['campus_id', 'cycle'])->on('campus_cycles')->restrictOnDelete();
            $table->string('public_code', 80);
            $table->string('title', 160);
            $table->string('diploma')->nullable();
            $table->string('domain')->nullable();
            $table->string('domain_name')->nullable();
            $table->string('track')->nullable();
            $table->jsonb('schedules')->default('[]');
            $table->jsonb('sessions')->default('[]');
            $table->decimal('duration', 6, 2)->nullable();
            $table->string('duration_unit', 16)->nullable();
            $table->string('admission_level', 80)->nullable();
            $table->string('selection')->nullable();
            $table->integer('application_fee_xaf')->nullable();
            $table->date('application_fee_confirmed_on')->nullable();
            $table->string('diploma_issuer', 120)->nullable();
            $table->date('details_declared_on')->nullable();
            $table->string('source')->default('ntanova');
            $table->integer('revision')->default(1);
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['campus_id', 'public_code']);
            $table->unique(['campus_id', 'cycle', 'id']);
        });
        DB::statement("alter table campus_programs
            add constraint campus_programs_valides check (
                btrim(title) <> '' and public_code ~ '^[a-z0-9]+(-[a-z0-9]+)*$' and revision > 0
                and jsonb_typeof(schedules) = 'array' and jsonb_typeof(sessions) = 'array'
                and (duration is null) = (duration_unit is null)
                and duration > 0 and duration_unit in ('mois','annee')
            ),
            add constraint campus_programs_frais_confirmes check (
                (application_fee_xaf is null) = (application_fee_confirmed_on is null)
                and application_fee_xaf >= 0 and application_fee_confirmed_on >= details_declared_on
            )");
    }

    public function down(): void
    {
        if (DB::table('campus_cycles')->exists() || DB::table('education_domains')->exists()) {
            throw new LogicException('Des cycles ou des domaines existent. Restaurer une sauvegarde vérifiée avant tout retour.');
        }
        Schema::drop('campus_programs');
        Schema::drop('campus_cycles');
        Schema::drop('education_domains');
    }
};
