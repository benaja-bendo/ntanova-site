<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

#[Hidden(['path', 'sha256'])]
final class SchoolReportPhoto extends Model
{
    use HasUuids;

    public const ROLES = ['signboard' => 'Enseigne', 'programs_board' => 'Programmes', 'brochure' => 'Prospectus', 'building' => 'Bâtiment', 'entrance' => 'Entrée', 'courtyard' => 'Cour', 'room_empty' => 'Salle vide', 'sports_ground' => 'Terrain de sport', 'enrollment_poster' => 'Affiche d’inscription'];

    /** Ce qui montre l'école, et le sujet de la vue sur sa page. Un prospectus ou une affiche porte des prix et des numéros : jamais proposés. */
    public const POUR_LA_PAGE = ['signboard' => 'autre', 'building' => 'batiment', 'entrance' => 'batiment', 'courtyard' => 'cour', 'room_empty' => 'classe', 'sports_ground' => 'sport'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['subjects' => 'array'];
    }

    /** Le fichier reçu du relais, seulement s'il est là et intact. */
    public function octets(): ?string
    {
        $contenu = Storage::disk(config('espaces.disque'))->get($this->path);

        return $contenu !== null && hash_equals($this->sha256, hash('sha256', $contenu)) ? $contenu : null;
    }
}
