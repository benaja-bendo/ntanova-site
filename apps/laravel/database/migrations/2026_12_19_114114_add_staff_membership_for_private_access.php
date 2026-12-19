<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table school_memberships drop constraint school_memberships_role_known,
            add constraint school_memberships_role_known check (role in ('directeur', 'gestionnaire_de_page', 'responsable_de_page', 'personnel'))");
    }

    public function down(): void
    {
        DB::statement("alter table school_memberships drop constraint school_memberships_role_known,
            add constraint school_memberships_role_known check (role in ('directeur', 'gestionnaire_de_page', 'responsable_de_page'))");
    }
};
