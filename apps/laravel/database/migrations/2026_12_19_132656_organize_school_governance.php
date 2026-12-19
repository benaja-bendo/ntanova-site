<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('school_memberships')->where('role', 'directeur')->whereNull('revoked_at')
            ->select('institution_id', 'campus_id')->groupBy('institution_id', 'campus_id')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Plusieurs directions sur un même périmètre. Faire examiner les mandats avant de migrer.');
        }
        Schema::create('school_ownerships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('institution_id')->constrained()->restrictOnDelete();
            $table->uuid('campus_id')->nullable();
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('verified_by')->constrained('users')->restrictOnDelete();
            $table->string('verification_channel');
            $table->date('verified_on');
            $table->text('evidence');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
        });
        DB::statement("alter table school_ownerships add constraint ownership_verified check (
            verified_by <> user_id and verification_channel in ('appel','sur_place','ecrit')
            and (revoked_at is null)=(revoked_by is null) and (revoked_at is null)=(revocation_reason is null))");
        DB::statement('create unique index ownership_single_scope on school_ownerships(institution_id,campus_id,user_id) nulls not distinct where revoked_at is null');

        Schema::create('governance_cases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('institution_id')->constrained()->restrictOnDelete();
            $table->uuid('campus_id')->nullable();
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->restrictOnDelete();
            $table->foreignUuid('opened_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->text('decision')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        DB::statement('create unique index governance_one_open on governance_cases(institution_id,campus_id) nulls not distinct where closed_at is null');

        Schema::table('school_memberships', function (Blueprint $table) {
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
        });
        DB::statement('alter table school_memberships add constraint membership_dates check (ends_at is null or starts_at is null or starts_at < ends_at)');
        DB::statement("create unique index one_unscheduled_director on school_memberships(institution_id,campus_id) nulls not distinct where role='directeur' and revoked_at is null and ends_at is null");

        Schema::table('school_invitations', function (Blueprint $table) {
            $table->foreignUuid('ownership_id')->nullable()->constrained('school_ownerships')->restrictOnDelete();
            $table->foreignUuid('predecessor_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->timestamp('takes_office_at')->nullable();
            $table->string('authority')->nullable();
            $table->string('authority_snapshot', 64)->nullable();
            $table->timestamp('succession_cancelled_at')->nullable();
        });
        DB::statement("alter table school_invitations add constraint appointment_only_for_director check (
            role='directeur' or (ownership_id is null and predecessor_id is null and authority is null and takes_office_at is null))");
    }

    public function down(): void
    {
        if (DB::table('school_ownerships')->exists() || DB::table('governance_cases')->exists()
            || DB::table('school_invitations')->whereNotNull('authority')->exists()
            || DB::table('school_memberships')->whereNotNull('starts_at')->orWhereNotNull('ends_at')->exists()) {
            throw new RuntimeException('Préserver les vérifications, limites et nominations. Restaurer la copie précédente.');
        }
        Schema::table('school_invitations', fn (Blueprint $table) => $table->dropColumn(['ownership_id', 'predecessor_id', 'takes_office_at', 'authority', 'authority_snapshot', 'succession_cancelled_at']));
        Schema::table('school_memberships', fn (Blueprint $table) => $table->dropColumn(['starts_at', 'ends_at']));
        Schema::drop('governance_cases');
        Schema::drop('school_ownerships');
    }
};
