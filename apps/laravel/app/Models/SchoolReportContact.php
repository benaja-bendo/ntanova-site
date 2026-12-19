<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @property array<string,mixed> $details */
#[Hidden(['details'])]
final class SchoolReportContact extends Model
{
    use HasUuids;

    public const FONCTIONS = ['promoteur' => 'Promoteur', 'directeur_general' => 'Direction générale', 'directeur' => 'Direction', 'gestionnaire_comptable' => 'Gestion ou comptabilité', 'secretariat' => 'Secrétariat', 'autre' => 'Autre', 'enseignant' => 'Enseignement'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['details' => 'encrypted:array'];
    }
}
