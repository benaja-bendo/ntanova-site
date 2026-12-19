<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_invitations', function (Blueprint $table) {
            $table->foreignUuid('inviter_membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->boolean('from_administration')->nullable();
        });
        DB::statement('alter table school_invitations add constraint school_invitation_single_origin check (inviter_membership_id is null or from_administration is false)');
    }

    public function down(): void
    {
        if (DB::table('school_invitations')->whereNotNull('from_administration')->where('status', 'en_attente')->exists()) {
            throw new RuntimeException('Des invitations utilisent cette vérification de mandat.');
        }
        Schema::table('school_invitations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inviter_membership_id');
            $table->dropColumn('from_administration');
        });
    }
};
