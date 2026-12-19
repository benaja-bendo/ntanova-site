<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_functions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('institution_id')->constrained()->restrictOnDelete();
            $table->uuid('campus_id')->nullable();
            $table->foreign(['campus_id', 'institution_id'])->references(['id', 'institution_id'])->on('campuses')->restrictOnDelete();
            $table->unique(['id', 'institution_id']);
            $table->string('template');
            $table->string('name', 80);
            $table->jsonb('permissions');
            $table->integer('revision')->default(1);
            $table->timestamps();
        });
        DB::statement("alter table school_functions add constraint school_function_permissions check (
            jsonb_typeof(permissions)='array' and permissions <@ '[\"page.consulter\",\"page.proposer\"]'::jsonb
            and (not permissions @> '[\"page.proposer\"]'::jsonb or permissions @> '[\"page.consulter\"]'::jsonb)
        )");
        Schema::create('school_function_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('school_function_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->string('name', 80);
            $table->jsonb('permissions');
            $table->integer('revision');
            $table->timestamp('created_at');
            $table->unique(['school_function_id', 'revision']);
        });

        foreach (['school_memberships', 'school_invitations'] as $nom) {
            Schema::table($nom, function (Blueprint $table) use ($nom) {
                $table->uuid('school_function_id')->nullable();
                $table->foreign(['school_function_id', 'institution_id'], $nom.'_school_function_fk')->references(['id', 'institution_id'])->on('school_functions')->restrictOnDelete();
            });
            DB::statement("alter table $nom add constraint ".$nom."_local_function check (school_function_id is null or (role='personnel' and campus_id is not null))");
        }
        DB::statement("alter table school_invitations drop constraint school_invitations_role_known,
            add constraint school_invitations_role_known check (role in ('directeur','gestionnaire_de_page','personnel')),
            add column function_revision int,
            add constraint school_invitations_function_revision check ((role='personnel')=(school_function_id is not null) and (school_function_id is null)=(function_revision is null))");
        DB::statement('drop index school_memberships_open_unique');
        DB::statement('drop index school_invitations_pending_unique');
        DB::statement("create unique index school_memberships_open_unique on school_memberships(user_id,institution_id,campus_id,role,school_function_id) nulls not distinct where status in ('actif','suspendu')");
        DB::statement("create unique index school_invitations_pending_unique on school_invitations(email,institution_id,campus_id,role,school_function_id) nulls not distinct where status='en_attente'");
        DB::unprepared(<<<'SQL'
            create or replace function verifier_portee_fonction() returns trigger language plpgsql as $$
            begin
                if new.school_function_id is not null and not exists(
                    select 1 from school_functions where id=new.school_function_id and institution_id=new.institution_id
                    and (campus_id is null or campus_id=new.campus_id)
                ) then
                    raise exception 'Fonction hors site' using errcode='23514';
                end if;
                return new;
            end;
            $$;
            create trigger verifier_fonction_mandat before insert or update of school_function_id, campus_id, institution_id on school_memberships
                for each row execute function verifier_portee_fonction();
            create trigger verifier_fonction_invitation before insert or update of school_function_id, campus_id, institution_id on school_invitations
                for each row execute function verifier_portee_fonction();
        SQL);
    }

    public function down(): void
    {
        if (DB::table('school_functions')->exists()) {
            throw new RuntimeException('Préserver les fonctions et leurs attributions. Restaurer la copie précédente.');
        }
        DB::statement('drop trigger verifier_fonction_mandat on school_memberships');
        DB::statement('drop trigger verifier_fonction_invitation on school_invitations');
        DB::statement('drop function verifier_portee_fonction()');
        DB::statement("alter table school_invitations drop constraint school_invitations_role_known,
            add constraint school_invitations_role_known check (role in ('directeur','gestionnaire_de_page')), drop column function_revision");
        foreach (['school_memberships', 'school_invitations'] as $nom) {
            Schema::table($nom, fn (Blueprint $table) => $table->dropColumn('school_function_id'));
        }
        DB::statement("create unique index school_memberships_open_unique on school_memberships(user_id,institution_id,campus_id,role) nulls not distinct where status in ('actif','suspendu')");
        DB::statement("create unique index school_invitations_pending_unique on school_invitations(email,institution_id,campus_id,role) nulls not distinct where status='en_attente'");
        Schema::drop('school_function_versions');
        Schema::drop('school_functions');
    }
};
