<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['campus_section_proposals', 'program_proposals'];

    /** NTanova prépare une correction ; l'école qui a un compte la confirme ou la refuse avant toute publication. */
    public function up(): void
    {
        foreach (self::TABLES as $nom) {
            Schema::table($nom, function (Blueprint $table): void {
                // Présente, elle dit que l'école devait répondre, et jusqu'à quand. Elle reste une fois la réponse donnée.
                $table->timestampTz('confirmation_due_at')->nullable();
            });
        }
        $this->poserLesRegles(true);
        foreach (self::TABLES as $nom) {
            DB::statement(<<<SQL
                alter table {$nom} add constraint {$nom}_confirmation check (
                    (status not in ('a_confirmer','confirmee','sans_reponse') or confirmation_due_at is not null)
                    and (status not in ('a_confirmer','sans_reponse') or confirmed_by is null)
                    and (confirmation_due_at is null or (
                        founder_exception = false
                        and status not in ('envoyee','precision','acceptee')
                        and (status not in ('confirmee','diffusee','echec','constatee') or confirmed_by is not null)
                        and (confirmed_by is null or confirmed_by <> author_id)
                    ))
                )
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $nom) {
            if (DB::table($nom)->whereNotNull('confirmation_due_at')->exists()) {
                throw new LogicException('Des corrections envoyées à une école existent. Restaurer une sauvegarde avant tout retour.');
            }
        }
        foreach (self::TABLES as $nom) {
            DB::statement("alter table {$nom} drop constraint {$nom}_confirmation");
        }
        $this->poserLesRegles(false);
        foreach (self::TABLES as $nom) {
            Schema::table($nom, fn (Blueprint $table) => $table->dropColumn('confirmation_due_at'));
        }
    }

    /** Les règles d'avant, plus les trois états et la publication par l'auteur une fois l'école d'accord. */
    private function poserLesRegles(bool $confirmation): void
    {
        $etats = $confirmation ? ",'a_confirmer','confirmee','sans_reponse'" : '';
        $enAttente = $confirmation ? ",'a_confirmer','confirmee'" : '';
        $parEcole = $confirmation ? <<<'SQL'
            or (confirmation_due_at is not null and confirmed_by is not null
                and confirmed_by <> decided_by and confirmed_by <> published_by)
            SQL : '';
        $sansQuestion = $confirmation ? 'or confirmation_due_at is not null' : '';
        $preuve = $confirmation
            ? '((confirmation_due_at is null and (membership_id is null) = (evidence is not null)) or (confirmation_due_at is not null and evidence is not null))'
            : '(membership_id is null) = (evidence is not null)';

        foreach (['campus_section_proposals' => ['status', 'independence'], 'program_proposals' => ['status', 'source', 'independence']] as $nom => $regles) {
            foreach ($regles as $regle) {
                DB::statement("alter table {$nom} drop constraint {$nom}_{$regle}");
            }
        }
        DB::statement(<<<SQL
            alter table campus_section_proposals
                add constraint campus_section_proposals_status check (
                    status in ('envoyee','precision','acceptee','refusee','retiree','diffusee','echec','constatee','remplacee'{$etats})
                    and section in (
                        'identite','localisation','enseignement','equipements','places_effectifs','mot_direction',
                        'photos','admissions','agrements','actualites','telephone'
                    )
                    and operation in ('enregistrer','retirer')
                    and (section <> 'telephone' or (operation = 'retirer' and urgent = true))
                    and (urgent = false or operation = 'retirer')
                    and revision > 0 and base_version >= 0
                ),
                add constraint campus_section_proposals_independence check (
                    (
                        (founder_exception = false
                            and author_id <> decided_by and author_id <> published_by
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        or
                        (founder_exception = true and membership_id is null and confirmed_by is null)
                        {$parEcole}
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or published_by is not null)
                )
            SQL);
        DB::statement(<<<SQL
            alter table program_proposals
                add constraint program_proposals_status check (
                    status in ('preparee','contactee','recue','envoyee','precision','acceptee','refusee','retiree','diffusee','echec','constatee','remplacee'{$etats})
                    and operation in ('creer','corriger','retirer','ajouter_groupe','modifier_groupe','retirer_groupe')
                    and revision > 0 and base_version >= 0
                    and (operation = 'creer') = (base_revision is null)
                    and (program_id is not null or operation = 'creer')
                    and (session_code is not null) = (operation in ('modifier_groupe','retirer_groupe'))
                ),
                add constraint program_proposals_source check (
                    (membership_id is null or (missing is null and founder_exception = false) {$sansQuestion})
                    and (membership_id is not null or missing is not null or founder_exception = true {$sansQuestion})
                    and (membership_id is null) = (membership_revision is null)
                    and (membership_id is null) = (confirmed_by is null)
                    and {$preuve}
                    and (proposed_at is null) = (payload is null)
                    and (status in ('preparee','contactee','recue','retiree','remplacee') or proposed_at is not null)
                ),
                add constraint program_proposals_independence check (
                    (
                        (founder_exception = false
                            and author_id <> decided_by and author_id <> published_by
                            and confirmed_by <> decided_by and confirmed_by <> published_by)
                        or
                        (founder_exception = true and author_id = decided_by and author_id = published_by)
                        {$parEcole}
                    )
                    and (decided_at is null) = (decided_by is null)
                    and (published_at is null) = (published_by is null)
                    and (status not in ('acceptee','diffusee','echec','constatee') or decided_by is not null)
                    and (status not in ('diffusee','echec','constatee') or (published_by is not null and program_id is not null))
                    and (status <> 'constatee' or observed_at is not null)
                )
            SQL);
        DB::statement('drop index program_gap_en_cours');
        DB::statement("create unique index program_gap_en_cours on program_proposals (campus_id, program_id, missing, session_code) nulls not distinct
            where missing is not null and status in ('preparee','contactee','recue','envoyee','precision','acceptee'{$enAttente})");
    }
};
