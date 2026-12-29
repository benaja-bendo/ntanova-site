<?php

namespace App\Actions\Reprise;

use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use Illuminate\Contracts\Encryption\DecryptException;

/** Valeurs déterministes pour le HMAC. Le chiffrement aléatoire intervient seulement à l’écriture. */
final readonly class ComplementRelais
{
    public const FAMILLES = [
        'school_reports' => 'attentes',
        'school_report_photos' => 'originaux',
        'school_report_contacts' => 'contacts_prives',
        'relay_payout_credits' => 'gains',
        'relay_payout_transfers' => 'versements',
    ];

    public const CHIFFRES = ['school_reports' => SchoolReport::class, 'school_report_contacts' => SchoolReportContact::class];

    /**
     * @param  array<string,list<array<string,mixed>>>  $tables
     * @param  array<string,array{gagne:int,verse:int,solde:int}>  $soldes
     */
    public function __construct(public array $tables, public array $soldes) {}

    /** @param array<string,mixed> $ligne
     * @return array<string,mixed>
     */
    public static function destination(string $table, array $ligne): array
    {
        $classe = self::CHIFFRES[$table];

        return (new $classe)->forceFill($ligne)->getAttributes();
    }

    /** @param array<string,mixed> $attendu */
    public static function identique(string $table, array $attendu, object $enregistrement): bool
    {
        $classe = self::CHIFFRES[$table];
        $objet = (new $classe)->newFromBuilder((array) $enregistrement);
        try {
            foreach ($attendu as $cle => $valeur) {
                $lu = in_array($cle, ['evidence', 'dialogue', 'details'], true)
                    ? $objet->getAttribute($cle) : $objet->getRawOriginal($cle);
                // Les casts JSON de Laravel relisent une coordonnée 12.0 comme l’entier 12.
                if (is_array($valeur)) {
                    $valeur = json_decode(json_encode($valeur, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                }
                if ($lu !== $valeur) {
                    return false;
                }
            }
        } catch (DecryptException) {
            return false;
        }

        return true;
    }
}
