<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('campuses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('institution_id')->index()->constrained()->restrictOnDelete();
            $table->string('label', 120)->nullable();
            $table->string('publication')->default('brouillon');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('alter table campuses add constraint campuses_label_length check (length(btrim(label)) between 1 and 120)');
        DB::statement("alter table campuses add constraint campuses_publication_known check (publication in ('brouillon', 'publiee', 'retiree'))");
        DB::statement("alter table campuses add constraint campuses_retired_has_date check (publication <> 'retiree' or retired_at is not null)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campuses');
    }
};
