<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Une école sans compte donne son accord de vive voix : NTanova le note, avec sa preuve privée. L'école pourra le confirmer. */
    public function up(): void
    {
        Schema::table('publication_agreements', function (Blueprint $table): void {
            $table->foreignUuid('membership_id')->nullable()->change();
            $table->integer('membership_revision')->nullable()->change();
            $table->text('evidence')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
        });
        $this->poserLaRegle(<<<'SQL'
            (
                (source = 'espace_ecole' and membership_id is not null and membership_revision is not null
                    and evidence is null and confirmed_at is null
                    and (verified_by is null or author_id <> verified_by)
                    and (published_by is null or author_id <> published_by))
                or
                (source = 'ntanova' and evidence is not null and status not in ('soumis','refuse')
                    and (membership_id is null) = (confirmed_at is null)
                    and (membership_id is null) = (membership_revision is null))
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('publication_agreements')->where('source', 'ntanova')->exists()) {
            throw new LogicException('Des accords notés par NTanova existent. Restaurer une sauvegarde avant tout retour.');
        }
        $this->poserLaRegle(<<<'SQL'
            source = 'espace_ecole'
            and (verified_by is null or author_id <> verified_by)
            and (published_by is null or author_id <> published_by)
            SQL);
        Schema::table('publication_agreements', function (Blueprint $table): void {
            $table->dropColumn(['evidence', 'confirmed_at']);
            $table->foreignUuid('membership_id')->nullable(false)->change();
            $table->integer('membership_revision')->nullable(false)->change();
        });
    }

    private function poserLaRegle(string $origine): void
    {
        DB::statement('alter table publication_agreements drop constraint valid_agreement');
        DB::statement(<<<SQL
            alter table publication_agreements add constraint valid_agreement check (
                section in ('telephone','frais') and edition > 0 and revision > 0
                and status in ('soumis','verifie','refuse','diffuse','echec','constate','retire','remplace')
                and {$origine}
                and (status not in ('verifie','diffuse','echec','constate') or (verified_at is not null and verified_by is not null))
                and (status not in ('diffuse','echec','constate') or (published_at is not null and published_by is not null))
                and (status <> 'constate' or observed_at is not null)
                and ((status in ('retire','remplace','refuse')) = (closed_at is not null and closed_by is not null))
            )
            SQL);
    }
};
