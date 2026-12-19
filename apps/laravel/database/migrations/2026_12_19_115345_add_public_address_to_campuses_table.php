<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campus_public_numbers', function (Blueprint $table) {
            $table->integer('number')->primary();
        });
        Schema::table('campuses', function (Blueprint $table) {
            $table->integer('public_number')->nullable()->unique();
            $table->string('public_slug')->nullable();
        });
        DB::unprepared(<<<'SQL'
            alter table campuses add constraint campuses_public_address check (
                (public_number is null and public_slug is null)
                or (public_number is not null and public_number between 100000 and 999999
                    and public_slug is not null and public_slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$')
            );
            create or replace function garder_numero_public() returns trigger language plpgsql as $$
            begin
                if tg_op = 'UPDATE' and old.public_number is not null then
                    if new.public_number is distinct from old.public_number or new.public_slug is distinct from old.public_slug then
                        raise exception 'Adresse publique immuable' using errcode = '23514';
                    end if;
                elsif new.public_number is not null then
                    insert into campus_public_numbers(number) values(new.public_number);
                end if;
                return new;
            end;
            $$;
            create trigger reserver_numero_public before insert or update of public_number, public_slug on campuses
                for each row execute function garder_numero_public();
        SQL);
        Schema::create('publication_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('campus_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->text('reason');
            $table->integer('version');
            $table->timestamp('created_at');
            $table->unique(['campus_id', 'version']);
        });
    }

    public function down(): void
    {
        if (DB::table('campus_public_numbers')->exists() || DB::table('publication_decisions')->exists()) {
            throw new RuntimeException('Préserver les adresses et décisions. Restaurer la copie précédente.');
        }
        Schema::drop('publication_decisions');
        DB::statement('drop trigger reserver_numero_public on campuses');
        DB::statement('drop function garder_numero_public()');
        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn(['public_number', 'public_slug']));
        Schema::drop('campus_public_numbers');
    }
};
