<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_links', function (Blueprint $table): void {
            $table->timestamp('invitation_expires_at')->nullable();
        });
        if (DB::table('academic_links')->where('status', 'invitation')->exists()) {
            throw new RuntimeException('Examiner les invitations sans échéance avant cette migration.');
        }
        DB::statement("alter table academic_links add constraint academic_invitation_limit check (status <> 'invitation' or (invitation_expires_at is not null and invitation_expires_at>verified_at))");
    }

    public function down(): void
    {
        if (DB::table('academic_links')->whereNotNull('invitation_expires_at')->exists()) {
            throw new RuntimeException('Préserver les échéances des invitations. Utiliser une copie isolée.');
        }
        DB::statement('alter table academic_links drop constraint academic_invitation_limit');
        Schema::table('academic_links', fn (Blueprint $table) => $table->dropColumn('invitation_expires_at'));
    }
};
