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
            $table->timestamp('access_starts_at')->nullable();
            $table->timestamp('access_ends_at')->nullable();
        });
        Schema::table('school_memberships', function (Blueprint $table) {
            $table->integer('revision')->default(1);
        });
        DB::statement("alter table school_invitations add constraint delegated_access_dates check (
            (access_starts_at is null and access_ends_at is null) or (role='personnel' and inviter_membership_id is not null
            and (access_starts_at is null or access_ends_at is null or access_starts_at < access_ends_at)))");
    }

    public function down(): void
    {
        if (DB::table('school_invitations')->whereNotNull('access_starts_at')->orWhereNotNull('access_ends_at')->exists()) {
            throw new RuntimeException('Préserver les échéances des accès. Restaurer la copie précédente.');
        }
        Schema::table('school_invitations', fn (Blueprint $table) => $table->dropColumn(['access_starts_at', 'access_ends_at']));
        Schema::table('school_memberships', fn (Blueprint $table) => $table->dropColumn('revision'));
    }
};
