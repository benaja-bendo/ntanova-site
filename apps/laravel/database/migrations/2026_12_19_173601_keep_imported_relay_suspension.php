<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Une suspension reprise de l’ancien système n’a ni auteur ni date connus : les deux restent vides. */
    public function up(): void
    {
        $this->contrainte("status = 'suspendue' and ((decided_by is null and decided_at is null)
                or (decided_by is not null and decided_by <> user_id and decided_at is not null))");
    }

    public function down(): void
    {
        if (DB::table('relay_applications')->where('status', 'suspendue')->whereNull('decided_by')->exists()) {
            throw new RuntimeException('Une suspension reprise est en cours. Restaurer la copie antérieure.');
        }
        $this->contrainte("status = 'suspendue' and decided_by is not null and decided_by <> user_id and decided_at is not null");
    }

    private function contrainte(string $suspension): void
    {
        DB::statement("alter table relay_applications drop constraint relay_application_status,
            add constraint relay_application_status check (
                (status in ('attente','retiree') and decided_by is null and decided_at is null)
                or (status in ('acceptee','refusee') and decided_by is not null and decided_by <> user_id and decided_at is not null)
                or ($suspension))");
    }
};
