<?php

namespace App\Actions\Ecoles;

use Illuminate\Support\Facades\DB;

/** Ce qui est relié à un lieu, table par table : de quoi savoir si quelque chose de nouveau est arrivé depuis un geste. */
final class SuiviDuLieu
{
    /** Les visites de la page ne comptent pas. */
    private const TABLES = [
        'campus_cycles' => 'les niveaux ont changé', 'campus_programs' => 'les formations ont changé', 'campus_fees' => 'les prix ont changé',
        'campus_media' => 'les photos ont changé', 'campus_section_proposals' => 'une correction est arrivée', 'program_proposals' => 'une formation a été proposée',
        'campus_publication_proposals' => 'une mise en ligne a été préparée', 'publication_agreements' => 'un accord a été donné',
        'page_confirmations' => 'l’école a répondu à propos de sa page', 'school_reports' => 'un relevé ou un signalement est arrivé',
        'field_submissions' => 'un relevé est arrivé', 'public_requests' => 'un message est arrivé', 'representation_requests' => 'quelqu’un a demandé à représenter ce lieu',
        'access_cases' => 'une demande d’aide est arrivée', 'relay_missions' => 'une visite a été confiée à un relais', 'campus_aliases' => 'une ancienne adresse mène à ce lieu',
    ];

    /** Ces tables ne datent pas leurs changements. Un message lu n'est pas un message nouveau. */
    private const SANS_DATE = ['field_submissions' => 'status', 'public_requests' => null, 'campus_aliases' => null];

    /** @return array<string, string> */
    public static function empreintes(string $site): array
    {
        $lire = function (string $table) use ($site): string {
            $colonne = array_key_exists($table, self::SANS_DATE) ? self::SANS_DATE[$table] : 'updated_at';

            return hash('sha256', DB::table($table)->where('campus_id', $site)->orderBy('id')->get(array_filter(['id', $colonne]))->toJson());
        };

        return array_map($lire, array_combine(array_keys(self::TABLES), array_keys(self::TABLES)));
    }

    /**
     * @param  array<string, string>  $avant
     * @return list<string> ce qui est arrivé depuis, en quelques mots
     */
    public static function nouveau(string $site, array $avant): array
    {
        return array_map(fn (string $table): string => self::TABLES[$table], array_keys(array_diff_assoc(self::empreintes($site), $avant)));
    }
}
