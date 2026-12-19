<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_report_photos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_report_id')->constrained()->restrictOnDelete();
            $table->string('role', 32);
            $table->string('path')->unique();
            $table->string('mime', 32);
            $table->integer('size');
            $table->integer('width');
            $table->integer('height');
            $table->string('taken_at', 40);
            $table->jsonb('subjects');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->index('school_report_id');
        });
        Schema::create('school_report_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_report_id')->constrained()->restrictOnDelete();
            $table->text('details');
            $table->timestamps();
            $table->index('school_report_id');
        });
        Schema::create('relay_diagnostics', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->string('code', 80);
            $table->string('version', 40)->nullable();
            $table->timestampTz('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_diagnostics');
        Schema::dropIfExists('school_report_contacts');
        Schema::dropIfExists('school_report_photos');
    }
};
