<?php

namespace App\Actions\Pages;

use App\Models\PublicationAgreement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * L'empreinte de ce qu'une page publique dit, relue dans la base et sans regarder l'heure : une annonce qui expire ne change
 * rien. Un changement non prévu change l'empreinte, et le oui de l'école ne le couvre plus.
 */
final class EmpreinteDePage
{
    /** Ce que lit une famille. */
    public const SUIVIES = [
        'campuses' => ['id', 'institution_id', 'label', 'shifts', 'page_version', 'public_number', 'department', 'city', 'district', 'neighbourhood', 'landmark',
            'longitude', 'latitude', 'position_source', 'origin', 'registry_source', 'located_at', 'curriculum_note', 'signboard_phone', 'public_phone',
            'public_phone_agreed_on', 'statement_body', 'statement_stated_on', 'teaching_languages', 'facts', 'contact_deadlines', 'admissions',
            'accreditations', 'posts', 'openings', 'class_sizes', 'show_openings_public', 'show_class_sizes_public', 'shifts_source',
            'shifts_declared_on', 'languages_source', 'languages_declared_on'],
        'institutions' => ['id', 'name', 'kind', 'acronym', 'founded_year', 'website_url', 'facebook_url', 'facebook_public'],
        'campus_cycles' => ['campus_id', 'cycle'],
        'campus_programs' => ['id', 'campus_id', 'cycle', 'public_code', 'title', 'diploma', 'domain', 'domain_name', 'track', 'schedules', 'sessions',
            'duration', 'duration_unit', 'admission_level', 'selection', 'application_fee_xaf', 'application_fee_confirmed_on', 'diploma_issuer',
            'details_declared_on', 'origin'],
        'campus_fees' => ['id', 'campus_id', 'cycle', 'program_id', 'level_label', 'minimum', 'maximum', 'period', 'period_detail', 'billed_months',
            'registration', 're_registration', 'canteen', 'canteen_period', 'school_year', 'declared_on', 'confirmed_on', 'note'],
        'campus_media' => ['id', 'campus_id', 'institution_id', 'kind', 'subject', 'source', 'public_code', 'sha256', 'thumb_sha256', 'caption',
            'alt_text', 'sort_order', 'taken_at'],
    ];

    /**
     * Ce qui ne se lit pas sur la page, ou n'en est que l'habillage. Une ligne retirée quitte la page : sa date n'ajoute rien.
     * Une visite a sa propre ligne et sa date : repasser devant l'école ne change rien à ce qu'elle a relu.
     */
    public const ECARTEES = [
        'campuses' => ['surveyed_at', 'publication', 'retired_at', 'created_at', 'updated_at', 'deleted_at', 'private_status', 'public_slug', 'registration_key',
            'division_id', 'source_publication', 'astro_verification_state', 'astro_verified_on', 'astro_verified_role', 'astro_school_declared_on',
            'astro_public_phone_agreed_on', 'profile_source', 'profile_declared_on', 'provenance_notes', 'publication_mode', 'page_options'],
        'institutions' => ['created_at', 'updated_at', 'deleted_at', 'brand_colour', 'emblem'],
        'campus_cycles' => ['id', 'retired_at', 'created_at', 'updated_at'],
        'campus_programs' => ['source', 'revision', 'retired_at', 'created_at', 'updated_at'],
        'campus_fees' => ['evidence', 'retired_at', 'created_at', 'updated_at'],
        'campus_media' => ['storage_path', 'thumb_path', 'width', 'height', 'retired_at', 'created_at', 'updated_at'],
    ];

    /**
     * Le même nombre de lectures pour une école et pour toutes.
     *
     * @param  list<string>  $ids
     * @return array<string,string> Par site.
     */
    public function pour(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $sites = DB::table('campuses')->whereIn('id', $ids)->select(self::SUIVIES['campuses'])->get()->keyBy('id');
        $ecoles = $sites->pluck('institution_id')->unique()->values()->all();
        $etablissements = DB::table('institutions')->whereIn('id', $ecoles)->select(self::SUIVIES['institutions'])->get()->keyBy('id');
        $listes = [
            $this->actives('campus_cycles', 'campus_id', $ids, 'cycle'),
            $this->actives('campus_programs', 'campus_id', $ids),
            $this->actives('campus_fees', 'campus_id', $ids),
            $this->actives('campus_media', 'campus_id', $ids),
        ];
        $communs = $this->actives('campus_media', 'institution_id', $ecoles);
        $accords = DB::table('publication_agreements')->whereIn('campus_id', $ids)->whereIn('status', PublicationAgreement::EN_LIGNE)->whereNull('closed_at')
            ->select(['id', 'campus_id', 'section', 'edition'])->orderBy('id')->get()->groupBy('campus_id');

        return $sites->map(fn (object $site): string => hash('sha256', json_encode([
            $site, $etablissements->get($site->institution_id), array_map(fn (Collection $liste) => $liste->get($site->id), $listes),
            $communs->get($site->institution_id), $accords->get($site->id),
        ], JSON_THROW_ON_ERROR)))->all();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<array-key,Collection<int,\stdClass>>
     */
    private function actives(string $table, string $cle, array $ids, string $ordre = 'id'): Collection
    {
        return DB::table($table)->whereIn($cle, $ids)->whereNull('retired_at')->select(self::SUIVIES[$table])->orderBy($ordre)->get()->groupBy($cle);
    }
}
