<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Un retrait urgent garde la demande qui l'a voulu, le temps que ce message existe. Le message effacé, le retrait reste. */
    public function up(): void
    {
        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->string('public_request_id', 11)->nullable()->index();
            $table->foreign('public_request_id')->references('id')->on('public_requests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('campus_section_proposals', function (Blueprint $table): void {
            $table->dropForeign(['public_request_id']);
            $table->dropColumn('public_request_id');
        });
    }
};
