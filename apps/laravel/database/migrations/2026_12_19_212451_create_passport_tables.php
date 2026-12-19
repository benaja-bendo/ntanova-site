<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Schéma Passport 13 adapté aux utilisateurs UUID, limité au flux code. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name')->unique();
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestamps();
        });
        foreach (['oauth_auth_codes', 'oauth_access_tokens'] as $nom) {
            Schema::create($nom, function (Blueprint $table) use ($nom): void {
                $table->char('id', 80)->primary();
                $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $table->foreignUuid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->index();
                if ($nom === 'oauth_access_tokens') {
                    $table->string('name')->nullable();
                    $table->timestamps();
                }
            });
        }
        Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->index();
        });
        Schema::create('browser_authorizations', function (Blueprint $table): void {
            $table->char('state_hash', 64)->primary();
            $table->foreignUuid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $table->string('challenge', 128);
            $table->foreignUuid('connection_id')->nullable()->constrained('browser_connections')->cascadeOnDelete();
            $table->char('code_hash', 64)->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('browser_authorizations');
        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_access_tokens');
        Schema::dropIfExists('oauth_auth_codes');
        Schema::dropIfExists('oauth_clients');
    }
};
