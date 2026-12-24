<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Le oui de l'école à sa page : donné dans son espace, ou noté par NTanova avec sa preuve privée. « fingerprint » reste ce
     * qu'elle a relu ; « page_fingerprint » est la version que ce oui couvre aujourd'hui. Les confirmations d'avant n'en ont
     * pas : rien ne prouve que la page n'a pas changé, elles n'accordent donc rien.
     */
    public function up(): void
    {
        Schema::table('page_confirmations', function (Blueprint $table): void {
            $table->foreignUuid('membership_id')->nullable()->change();
            $table->string('source', 20)->default('espace_ecole');
            $table->foreignUuid('author_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('evidence')->nullable();
            $table->string('page_fingerprint', 64)->nullable();
            $table->jsonb('carried_by')->default('[]');
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('closed_reason')->nullable();
            // La même version peut recevoir un oui au téléphone, puis la confirmation de la direction.
            $table->dropUnique(['campus_id', 'fingerprint']);
            $table->index(['campus_id', 'confirmed_at']);
        });
        DB::statement(<<<'SQL'
            alter table page_confirmations add constraint valid_page_confirmation check (
                (
                    (source = 'espace_ecole' and membership_id is not null and author_id is null and evidence is null)
                    or (source = 'ntanova' and membership_id is null and author_id is not null and evidence is not null)
                )
                and (closed_at is null) = (closed_by is null)
                and (closed_at is null) = (closed_reason is null)
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::table('page_confirmations')->where('source', 'ntanova')->orWhereNotNull('closed_at')->exists()
            || DB::table('page_confirmations')->groupBy('campus_id', 'fingerprint')->havingRaw('count(*) > 1')->select('campus_id')->exists()) {
            throw new LogicException('Des accords notés ou annulés existent. Restaurer une sauvegarde avant tout retour.');
        }
        DB::statement('alter table page_confirmations drop constraint valid_page_confirmation');
        Schema::table('page_confirmations', function (Blueprint $table): void {
            $table->dropIndex(['campus_id', 'confirmed_at']);
            $table->dropConstrainedForeignId('author_id');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['source', 'evidence', 'page_fingerprint', 'carried_by', 'closed_at', 'closed_reason']);
            $table->unique(['campus_id', 'fingerprint']);
            $table->foreignUuid('membership_id')->nullable(false)->change();
        });
    }
};
