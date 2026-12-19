<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geo_divisions', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary('id');
            $table->foreignUuid('parent_id')->nullable()->constrained('geo_divisions')->restrictOnDelete();
            $table->smallInteger('level');
            $table->string('kind');
            $table->string('country_code', 2);
            $table->string('name');
            $table->string('slug');
            $table->text('path')->unique();
        });

        Schema::table('campuses', function (Blueprint $table): void {
            $table->foreignUuid('division_id')->nullable()->constrained('geo_divisions')->restrictOnDelete();
            $table->string('neighbourhood', 100)->nullable();
            $table->string('landmark', 300)->nullable();
            $table->double('longitude')->nullable();
            $table->double('latitude')->nullable();
            $table->string('position_source')->nullable();
            $table->string('origin')->nullable();
            $table->string('source_publication')->nullable();
            $table->timestamp('surveyed_at')->nullable();
        });

        Schema::create('campus_aliases', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->text('address_path')->unique();
            $table->string('kind');
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
        });

        Schema::create('import_exceptions', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('family');
            $table->string('reason');
            $table->string('source_table');
            $table->jsonb('source_record');
        });

        Schema::create('field_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('relay_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('campus_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status');
            $table->string('sign_name', 200);
            $table->double('longitude')->nullable();
            $table->double('latitude')->nullable();
            $table->double('accuracy_m')->nullable();
            $table->timestampTz('taken_at', 6);
            $table->timestampTz('received_at', 6);
            $table->jsonb('payload');
            $table->string('origin');
            $table->index(['relay_id', 'received_at']);
            $table->index(['status', 'received_at']);
        });

        foreach (['campuses', 'field_submissions'] as $table) {
            DB::statement("alter table $table add constraint {$table}_position check (
                (longitude is null) = (latitude is null)
                and longitude between -180 and 180 and latitude between -90 and 90)");
        }
        DB::statement("alter table field_submissions add constraint field_submissions_coherence check (
            accuracy_m >= 0 and status in ('a_valider', 'accepte', 'a_corriger', 'refuse')
            and (status <> 'accepte' or campus_id is not null))");
    }

    public function down(): void
    {
        Schema::dropIfExists('field_submissions');
        Schema::dropIfExists('import_exceptions');
        Schema::dropIfExists('campus_aliases');
        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('division_id');
            $table->dropColumn(['neighbourhood', 'landmark', 'longitude', 'latitude', 'position_source', 'origin', 'source_publication', 'surveyed_at']);
        });
        Schema::dropIfExists('geo_divisions');
    }
};
