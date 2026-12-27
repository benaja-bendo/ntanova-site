<?php

namespace App\Support;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use Illuminate\Support\Collection;

/**
 * Les valeurs rangées en base, dites en français dans le dossier d'une école.
 * Une valeur que personne n'a prévue se dit « non précisée » : elle ne paraît jamais telle quelle.
 */
final class MotsDuDossier
{
    private const ORIGINES = [
        'admin' => 'Ajoutée par NTanova', 'administration' => 'Ajoutée par NTanova', 'field' => 'Relevée sur place', 'relais' => 'Relevée sur place',
        'school' => 'Déclarée par l’école', 'import' => 'Reprise d’une ancienne liste',
    ];

    private const ESPACES = [
        'ouvert' => 'Ouvert', 'suspendu' => 'Suspendu : l’école n’y entre plus', 'a_verifier' => 'Fermé, à vérifier avant de le rouvrir',
    ];

    private const EFFETS = [
        'alias_publics' => 'Anciennes adresses de la page', 'medias' => 'Photos et logo', 'accords_et_demandes' => 'Accords de publication',
        'propositions_ouvertes' => 'Changements en cours', 'mandats_de_site' => 'Comptes de ce site', 'mandats_globaux_source' => 'Comptes de tout l’établissement',
        'titres_globaux_source' => 'Promoteurs de l’établissement', 'invitations_ouvertes' => 'Invitations en attente', 'demandes_representation' => 'Demandes pour représenter l’école',
        'litiges_ouverts' => 'Désaccords ouverts', 'questions_familles' => 'Questions des familles', 'signalements_lies' => 'Relevés et signalements', 'missions_liees' => 'Visites confiées à un relais',
    ];

    public static function origine(?string $valeur): string
    {
        return self::ORIGINES[$valeur] ?? 'Origine non précisée';
    }

    /**
     * D'où vient une fiche : ce qu'elle dit d'elle-même, puis chaque note, une phrase par ligne. À ne montrer que dans l'administration.
     *
     * @return list<string>
     */
    public static function provenance(Campus $site): array
    {
        $date = fn (?string $jour, string $avant): ?string => filled($jour) ? $avant.Enseignement::date($jour) : null;
        $dire = fn (array $morceaux): string => implode(' · ', array_filter($morceaux));

        return [
            $dire([self::origine($site->origin), $site->profile_source ? self::source($site->profile_source) : null, $date($site->profile_declared_on, 'Déclarée le ')]),
            ...array_map(fn (array $note): string => $dire([
                isset($note['fiche']) ? 'Repris de « '.$note['fiche'].' »'.(($note['repris'] ?? []) === [] ? '' : ' pour : '.implode(', ', $note['repris'])) : null,
                isset($note['fiche_origine']) ? self::origine($note['fiche_origine']) : null,
                isset($note['origin']) || ! isset($note['fiche_origine']) ? self::source($note['origin'] ?? null) : null, $note['source_label'] ?? null, filled($note['source_reference'] ?? null) ? 'Référence : '.$note['source_reference'] : null,
                $date($note['source_date'] ?? null, 'datée du '), $date($note['saisi_le'] ?? null, 'notée le '),
            ]), $site->provenance_notes ?? []),
        ];
    }

    /** La fiche dit d'où elle vient. « Ajoutée par NTanova », sans rien d'autre, ne le dit pas. */
    public static function origineNotee(Campus $site): bool
    {
        return filled($site->provenance_notes) || $site->profile_source !== null || in_array($site->origin, ['relais', 'field', 'school', 'import'], true);
    }

    /**
     * Les notes écrites pour cette fiche, sans celles venues d'une fiche rangée avec elle.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function notesPropres(Campus $site): Collection
    {
        return collect($site->provenance_notes)->reject(fn (array $note): bool => isset($note['fiche']))->values();
    }

    public static function source(?string $valeur): string
    {
        return CampusPublicationProposal::ORIGINES[$valeur] ?? 'Source non précisée';
    }

    public static function position(?string $valeur): string
    {
        return ContenuRubrique::SOURCES_POSITION[$valeur] ?? 'Origine non précisée';
    }

    public static function espace(?string $valeur): string
    {
        return self::ESPACES[$valeur] ?? 'État à vérifier';
    }

    public static function effet(string $valeur): string
    {
        return self::EFFETS[$valeur] ?? 'Autre élément lié';
    }
}
