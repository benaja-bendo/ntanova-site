<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_requests', function (Blueprint $table): void {
            $table->timestamp('notice_first_at')->nullable();
            $table->string('notice_error', 24)->nullable();
            $table->uuid('notice_lease')->nullable();
            $table->index('notified_at');
        });
        Schema::create('public_request_quotas', function (Blueprint $table): void {
            $table->string('bucket', 72)->primary();
            $table->smallInteger('creations');
            $table->smallInteger('writes');
            $table->timestamp('expires_at')->index();
            $table->timestamp('limit_at')->nullable();
        });
        Schema::create('public_request_tasks', function (Blueprint $table): void {
            $table->string('task', 16)->primary();
            $table->timestamp('last_run');
        });
    }

    public function down(): void
    {
        Schema::drop('public_request_tasks');
        Schema::drop('public_request_quotas');
        Schema::table('public_requests', function (Blueprint $table): void {
            $table->dropIndex(['notified_at']);
            $table->dropColumn(['notice_first_at', 'notice_error', 'notice_lease']);
        });
    }
};
