<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', fn (Blueprint $table) => $table->string('private_status')->default('ouvert'));
        DB::statement("alter table campuses add constraint campuses_private_status_known check (private_status in ('ouvert', 'suspendu', 'a_verifier'))");
        DB::table('campuses')->where('publication', 'retiree')->update(['private_status' => 'a_verifier']);
    }

    public function down(): void
    {
        if (DB::table('campuses')->where('private_status', '!=', 'ouvert')->where('publication', '!=', 'retiree')->exists()) {
            throw new RuntimeException('Retour refusé pour préserver les suspensions privées.');
        }
        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn('private_status'));
    }
};
