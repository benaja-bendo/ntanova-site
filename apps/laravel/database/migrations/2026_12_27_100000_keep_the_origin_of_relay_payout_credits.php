<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D'où vient un gain : noté ici, noté à la main sur l'ancien site, ou calculé par lui sur un relevé accepté.
     * Seul ce calcul peut rester sans auteur, car personne ne l'a signé. La base exige alors le relevé repris qui le prouve.
     */
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table): void {
            $table->unique(['id', 'relay_id', 'status', 'origin'], 'field_submissions_preuve_de_gain');
        });

        Schema::table('relay_payout_credits', function (Blueprint $table): void {
            $table->string('origin', 24)->default('laravel');
            $table->foreignUuid('source_reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('source_earned_at', 6)->nullable();
            // Nulles pour un gain d'ici : la clé étrangère ne vise alors aucun relevé repris.
            $table->string('required_status')->nullable()->storedAs("case when origin = 'supabase_submission' then 'accepte' end");
            $table->string('required_origin')->nullable()->storedAs("case when origin = 'supabase_submission' then 'import' end");
            $table->uuid('recorded_by')->nullable()->change();
            $table->foreign(['source_id', 'relay_id', 'required_status', 'required_origin'], 'relay_payout_credits_releve_repris')
                ->references(['id', 'relay_id', 'status', 'origin'])->on('field_submissions')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            alter table relay_payout_credits
                add constraint relay_payout_credits_provenance check (
                    (origin = 'supabase_submission' and kind = 'releve' and source_id is not null and recorded_by is null
                        and source_earned_at is not null and isfinite(source_earned_at)
                        and earned_on = (source_earned_at at time zone 'Africa/Brazzaville')::date)
                    or ((origin = 'laravel' or (origin = 'supabase_manual' and kind = 'hors_application' and source_id is null))
                        and recorded_by is not null and source_reviewed_by is null and source_earned_at is null)
                )
            SQL);
        // Annulés compris : un relevé repris ne se compte qu'une fois.
        DB::statement("create unique index relay_payout_credits_reprise_unique on relay_payout_credits (source_id) where origin = 'supabase_submission'");
    }

    public function down(): void
    {
        DB::statement('lock table relay_payout_credits in access exclusive mode');
        if (DB::table('relay_payout_credits')->where('origin', '<>', 'laravel')->exists()) {
            throw new LogicException('Des gains de l’ancien site perdraient leur provenance. Restaurer une sauvegarde avant retour.');
        }
        DB::statement('drop index relay_payout_credits_reprise_unique');
        DB::statement('alter table relay_payout_credits drop constraint relay_payout_credits_provenance');
        Schema::table('relay_payout_credits', function (Blueprint $table): void {
            $table->dropForeign('relay_payout_credits_releve_repris');
            $table->dropConstrainedForeignId('source_reviewed_by');
            $table->dropColumn(['required_status', 'required_origin', 'origin', 'source_earned_at']);
            $table->uuid('recorded_by')->nullable(false)->change();
        });
        Schema::table('field_submissions', function (Blueprint $table): void {
            $table->dropUnique('field_submissions_preuve_de_gain');
        });
    }
};
