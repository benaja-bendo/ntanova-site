<?php

namespace App\Support;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\CampusPublicationProposal;
use App\Models\RelayMission;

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
        'litiges_ouverts' => 'Désaccords ouverts', 'questions_familles' => 'Questions des familles', 'signalements_lies' => 'Relevés et signalements', 'missions_liees' => 'Missions des relais',
    ];

    public static function origine(?string $valeur): string
    {
        return self::ORIGINES[$valeur] ?? 'Origine non précisée';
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

    public static function mission(?string $valeur): string
    {
        return RelayMission::ETATS[$valeur] ?? 'État non précisé';
    }

    public static function effet(string $valeur): string
    {
        return self::EFFETS[$valeur] ?? 'Autre élément lié';
    }
}
