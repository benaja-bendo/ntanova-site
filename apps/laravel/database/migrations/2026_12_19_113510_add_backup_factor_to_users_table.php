<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->text('backup_two_factor_secret')->nullable());
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('backup_two_factor_secret')->exists()) {
            throw new RuntimeException('Un appareil de secours est encore enregistré.');
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('backup_two_factor_secret'));
    }
};
