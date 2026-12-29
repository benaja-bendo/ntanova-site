<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_interventions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('admin_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->foreignUuid('campus_id')->nullable()->constrained('campuses')->nullOnDelete();
            $table->string('mode', 32);
            $table->string('scope', 32)->default('tout');
            $table->text('reason')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestamps();

            $table->index(['admin_user_id', 'ended_at', 'expires_at']);
            $table->index(['institution_id', 'started_at']);
        });

        DB::statement("alter table admin_interventions add constraint admin_interventions_mode check (mode in ('gestion', 'support') and scope in ('tout', 'page_publique', 'lecture'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_interventions');
    }
};
