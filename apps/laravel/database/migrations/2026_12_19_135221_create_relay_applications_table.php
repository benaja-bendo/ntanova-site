<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relay_applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->text('answer')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestampsTz();
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("create unique index relay_application_pending on relay_applications(user_id) where status='attente'");
        DB::statement("alter table relay_applications add constraint relay_application_status check (
            (status in ('attente','retiree') and decided_by is null and decided_at is null)
            or (status in ('acceptee','refusee','suspendue') and decided_by is not null and decided_by <> user_id and decided_at is not null)
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_applications');
    }
};
