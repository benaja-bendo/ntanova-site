<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['path', 'sha256'])]
final class SchoolReportPhoto extends Model
{
    use HasUuids;

    public const ROLES = ['signboard' => 'Enseigne', 'programs_board' => 'Programmes', 'brochure' => 'Prospectus', 'building' => 'Bâtiment', 'entrance' => 'Entrée', 'courtyard' => 'Cour', 'room_empty' => 'Salle vide', 'sports_ground' => 'Terrain de sport', 'enrollment_poster' => 'Affiche d’inscription'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['subjects' => 'array'];
    }
}
