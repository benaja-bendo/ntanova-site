<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->permissions(['page.consulter', 'page.proposer', 'telephone.autoriser']);
        Schema::create('publication_agreements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->foreignUuid('author_id')->constrained('users')->restrictOnDelete();
            $table->string('section', 20);
            $table->string('status', 20)->index();
            $table->string('source', 20);
            $table->integer('edition');
            $table->integer('revision')->default(1);
            $table->integer('membership_revision');
            $table->integer('function_revision')->nullable();
            $table->text('payload');
            $table->string('fingerprint', 64);
            $table->timestampTz('agreed_at');
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('observed_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->text('answer')->nullable();
            $table->timestampsTz();
            $table->unique(['campus_id', 'section', 'edition']);
        });
        DB::statement("alter table publication_agreements add constraint valid_agreement check (
           section in ('telephone','frais') and source='espace_ecole' and edition>0 and revision>0
           and status in ('soumis','verifie','refuse','diffuse','echec','constate','retire','remplace')
           and (verified_by is null or author_id <> verified_by)
           and (published_by is null or author_id <> published_by)
           and (status not in ('verifie','diffuse','echec','constate') or (verified_at is not null and verified_by is not null))
           and (status not in ('diffuse','echec','constate') or (published_at is not null and published_by is not null))
           and (status <> 'constate' or observed_at is not null)
           and ((status in ('retire','remplace','refuse')) = (closed_at is not null and closed_by is not null))
        )");
        DB::statement("create unique index agreements_pending on publication_agreements(campus_id,section) where status in ('soumis','verifie')");
        DB::statement("create unique index agreements_served on publication_agreements(campus_id,section) where status in ('diffuse','echec','constate')");
        Schema::create('page_confirmations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('school_memberships')->restrictOnDelete();
            $table->string('fingerprint', 64);
            $table->timestampTz('confirmed_at');
            $table->timestampsTz();
            $table->unique(['campus_id', 'fingerprint']);
        });
    }

    public function down(): void
    {
        $this->permissions(['page.consulter', 'page.proposer']);
        Schema::dropIfExists('page_confirmations');
        Schema::dropIfExists('publication_agreements');
    }

    /** @param list<string> $droits */
    private function permissions(array $droits): void
    {
        $liste = json_encode($droits, JSON_THROW_ON_ERROR);
        DB::statement('alter table school_functions drop constraint school_function_permissions');
        DB::statement("alter table school_functions add constraint school_function_permissions check (
                    jsonb_typeof(permissions)='array' and permissions <@ '$liste'::jsonb
                    and (not permissions @> '[\"page.proposer\"]'::jsonb or permissions @> '[\"page.consulter\"]'::jsonb)
                )");
    }
};
