<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'campus_publication_proposals';

    /** NTanova prépare une page entière ; l'école qui a un compte la lit et dit oui, puis la page paraît sans deuxième personne ici. */
    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table): void {
            // Présente, elle dit que l'école devait répondre, et jusqu'à quand. Elle reste une fois la réponse donnée.
            $table->timestampTz('confirmation_due_at')->nullable();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained('school_memberships')->restrictOnDelete();
            $table->integer('membership_revision')->nullable();
            $table->integer('function_revision')->nullable();
            $table->text('dialogue')->nullable();
            // Les demandes que contient la page, et celles laissées de côté : [{id, revision, kept}]. Aucun contenu.
            $table->jsonb('seen_sections')->nullable();
        });
        $this->poserLesRegles(true);
        DB::statement(<<<'SQL'
            alter table campus_publication_proposals add constraint campus_publication_proposals_confirmation check (
                (status not in ('a_confirmer','confirmee','sans_reponse') or confirmation_due_at is not null)
                and (status not in ('a_confirmer','sans_reponse') or confirmed_by is null)
                and (status <> 'confirmee' or confirmed_by is not null)
                and (confirmed_by is null or confirmation_due_at is not null)
                and (confirmed_by is null or confirmed_by <> author_id)
                and (confirmed_by is null) = (membership_id is null)
                and (membership_id is null) = (membership_revision is null)
                and (confirmation_due_at is null or (founder_exception = false and seen_sections is not null))
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->whereNotNull('confirmation_due_at')->exists()) {
            throw new LogicException('Des pages envoyées à une école existent. Restaurer une sauvegarde avant tout retour.');
        }
        DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_confirmation');
        $this->poserLesRegles(false);
        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropConstrainedForeignId('membership_id');
            $table->dropColumn(['confirmation_due_at', 'membership_revision', 'function_revision', 'dialogue', 'seen_sections']);
        });
    }

    /** Les règles d'avant, plus les trois états et la publication par l'auteur une fois l'école d'accord. */
    private function poserLesRegles(bool $confirmation): void
    {
        $etats = $confirmation ? ",'a_confirmer','confirmee','sans_reponse'" : '';
        $parEcole = $confirmation ? <<<'SQL'
            or (confirmation_due_at is not null and confirmed_by is not null
                and confirmed_by <> decided_by and confirmed_by <> published_by)
            SQL : '';
        foreach (['status', 'independence'] as $regle) {
            DB::statement('alter table campus_publication_proposals drop constraint campus_publication_proposals_'.$regle);
        }
        DB::statement(<<<SQL
            alter table campus_publication_proposals
                add constraint campus_publication_proposals_status check (
                    status in ('preparee','acceptee','publiee','echec','constatee','refusee','retiree','remplacee'{$etats})
                    and source_origin in ('relais','fondateur','declaration_ecole','signalement','institutionnel')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_publication_proposals_independence check (
                    (founder_exception = true or (author_id <> decided_by and author_id <> published_by) {$parEcole})
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','publiee','echec','constatee') or decided_by is not null)
                    and (status not in ('publiee','echec','constatee') or published_by is not null)
                )
            SQL);
    }
};
