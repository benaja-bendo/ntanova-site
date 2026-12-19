<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email', 254);
            $table->string('role');
            $table->foreignUuid('institution_id')->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('campus_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('status')->default('en_attente');
            $table->foreignUuid('invited_by')->index()->constrained('users')->restrictOnDelete();
            $table->string('verification_channel')->nullable();
            $table->date('verified_on')->nullable();
            $table->string('verification_note', 300)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignUuid('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            // Le site appartient à l'établissement de l'invitation. Avec un site nul, la clé composite ne contraint rien.
            $table->foreign(['campus_id', 'institution_id'], 'school_invitations_campus_institution_foreign')
                ->references(['id', 'institution_id'])->on('campuses')
                ->restrictOnUpdate()->restrictOnDelete();
        });

        DB::statement("alter table school_invitations add constraint school_invitations_email_normalised check (email = lower(email) and email <> '' and email = btrim(email))");
        DB::statement("alter table school_invitations add constraint school_invitations_role_known check (role in ('directeur', 'gestionnaire_de_page'))");
        DB::statement("alter table school_invitations add constraint school_invitations_status_known check (status in ('en_attente', 'acceptee', 'annulee', 'expiree'))");
        DB::statement("alter table school_invitations add constraint school_invitations_channel_known check (verification_channel is null or verification_channel in ('appel', 'sur_place', 'ecrit', 'autre'))");
        DB::statement("alter table school_invitations add constraint school_invitations_manager_has_campus check (role <> 'gestionnaire_de_page' or campus_id is not null)");
        DB::statement("alter table school_invitations add constraint school_invitations_director_is_verified check (role <> 'directeur' or (verification_channel is not null and verified_on is not null and btrim(coalesce(verification_note, '')) <> ''))");
        DB::statement("alter table school_invitations add constraint school_invitations_accepted_matches_status check ((status = 'acceptee') = (accepted_at is not null and accepted_by is not null and membership_id is not null) and (status = 'acceptee' or (accepted_at is null and accepted_by is null and membership_id is null)))");
        DB::statement("alter table school_invitations add constraint school_invitations_cancelled_matches_status check ((status = 'annulee') = (cancelled_at is not null) and (cancelled_by is null or cancelled_at is not null))");

        // Une seule invitation en attente par adresse, établissement, site et rôle (un site nul vaut tout l'établissement).
        DB::statement("create unique index school_invitations_pending_unique on school_invitations (email, institution_id, campus_id, role) nulls not distinct where status = 'en_attente'");
        DB::statement("create index school_invitations_pending_email_index on school_invitations (lower(email)) where status = 'en_attente'");
    }

    public function down(): void
    {
        Schema::dropIfExists('school_invitations');
    }
};
