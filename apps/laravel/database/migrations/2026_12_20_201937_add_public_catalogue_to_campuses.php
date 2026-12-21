<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Rubriques publiées et indivisibles à l'échelle d'un seul site. */
    private const RUBRIQUES = ['teaching_languages', 'facts', 'contact_deadlines', 'admissions', 'accreditations', 'posts', 'openings', 'class_sizes'];

    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table): void {
            $table->string('acronym')->nullable();
            $table->smallInteger('founded_year')->nullable();
            $table->text('website_url')->nullable();
            $table->text('facebook_url')->nullable();
        });
        Schema::table('campuses', function (Blueprint $table): void {
            $table->timestamp('located_at')->nullable();
            $table->text('curriculum_note')->nullable();
            $table->string('profile_source')->nullable();
            $table->date('profile_declared_on')->nullable();
            $table->string('signboard_phone', 15)->nullable();
            $table->string('public_phone', 15)->nullable();
            $table->date('public_phone_agreed_on')->nullable();
            $table->text('statement_body')->nullable();
            $table->date('statement_stated_on')->nullable();

            foreach (self::RUBRIQUES as $rubrique) {
                $table->jsonb($rubrique)->default('[]');
            }
        });
        DB::statement("alter table campuses add constraint campuses_telephone_affichable check (
            (public_phone is null) = (public_phone_agreed_on is null)
            and public_phone ~ '^[1-9][0-9]{7,14}$'
            and signboard_phone ~ '^[1-9][0-9]{7,14}$'
        )");
        foreach (self::RUBRIQUES as $rubrique) {
            DB::statement("alter table campuses add constraint campuses_{$rubrique}_list check (jsonb_typeof($rubrique) = 'array')");
        }
    }

    public function down(): void
    {
        if (DB::table('campuses')->whereNotNull('public_phone')->orWhereNotNull('signboard_phone')
            ->orWhereNotNull('located_at')->orWhereNotNull('curriculum_note')->orWhereNotNull('profile_source')
            ->orWhereNotNull('profile_declared_on')->orWhereNotNull('statement_body')->orWhereNotNull('statement_stated_on')
            ->orWhereRaw(implode(' or ', array_map(fn (string $rubrique): string => "$rubrique <> '[]'::jsonb", self::RUBRIQUES)))
            ->exists() || DB::table('institutions')->whereNotNull('acronym')->orWhereNotNull('founded_year')
            ->orWhereNotNull('website_url')->orWhereNotNull('facebook_url')->exists()) {
            throw new LogicException('Des rubriques existent. Restaurer une sauvegarde vérifiée avant tout retour.');
        }

        Schema::table('campuses', fn (Blueprint $table) => $table->dropColumn([
            'located_at', 'curriculum_note', 'profile_source', 'profile_declared_on', 'signboard_phone',
            'public_phone', 'public_phone_agreed_on', 'statement_body', 'statement_stated_on', ...self::RUBRIQUES,
        ]));
        Schema::table('institutions', fn (Blueprint $table) => $table->dropColumn(['acronym', 'founded_year', 'website_url', 'facebook_url']));
    }
};
