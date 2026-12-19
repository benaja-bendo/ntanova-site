<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Le journal ne se modifie ni ne s'efface, sauf dans une transaction de maintenance
     * qui pose `SET LOCAL ntanova.maintenance = 'oui'`.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function activity_log_protect() returns trigger
            language plpgsql
            as $$
            begin
                if coalesce(current_setting('ntanova.maintenance', true), '') = 'oui' then
                    if tg_op = 'DELETE' then
                        return old;
                    end if;

                    return new;
                end if;

                raise exception 'Le journal est protégé : % refusé sur activity_log.', tg_op
                    using errcode = 'insufficient_privilege';
            end;
            $$
            SQL);

        DB::unprepared('create trigger activity_log_no_change before update or delete on activity_log for each row execute function activity_log_protect()');
        DB::unprepared('create trigger activity_log_no_truncate before truncate on activity_log for each statement execute function activity_log_protect()');
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists activity_log_no_truncate on activity_log');
        DB::unprepared('drop trigger if exists activity_log_no_change on activity_log');
        DB::unprepared('drop function if exists activity_log_protect()');
    }
};
