<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->string('astro_verification_state')->nullable();
            $table->date('astro_verified_on')->nullable();
            $table->string('astro_verified_role')->nullable();
            $table->date('astro_school_declared_on')->nullable();
            $table->date('astro_public_phone_agreed_on')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropColumn(['astro_verification_state', 'astro_verified_on', 'astro_verified_role', 'astro_school_declared_on', 'astro_public_phone_agreed_on']);
        });
    }
};
