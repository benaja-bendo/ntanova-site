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
            $table->string('city', 120)->nullable();
            $table->string('district', 120)->nullable();
            $table->string('registration_key', 64)->nullable()->unique();
        });
        Schema::create('school_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('campus_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('origin');
            $table->string('school_name', 200);
            $table->string('city', 120)->nullable();
            $table->string('district', 120)->nullable();
            $table->string('kind');
            $table->text('evidence');
            $table->text('dialogue');
            $table->integer('revision')->default(1);
            $table->string('status')->default('soumis');
            $table->timestamps();
            $table->index(['author_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
        DB::statement("alter table school_reports
            add constraint school_reports_origin check (origin in ('particulier','relais','direction','administration')),
            add constraint school_reports_status check (status in ('soumis','precision','examen','refuse','retire','rattache')),
            add constraint school_reports_site check ((campus_id is not null) = (status = 'rattache'))");
    }

    public function down(): void
    {
        if (DB::table('school_reports')->exists()) {
            throw new RuntimeException('Préserver les signalements. Restaurer la copie précédente.');
        }
        Schema::drop('school_reports');
        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn(['city', 'district', 'registration_key']));
    }
};
