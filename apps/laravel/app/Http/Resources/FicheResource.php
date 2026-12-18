<?php

namespace App\Http\Resources;

use App\Metier\Annuaire\FichePublique;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin FichePublique */
final class FicheResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'numero' => $this->numero,
            'chemin' => $this->chemin(),
            'nom' => $this->nom,
            'etiquette' => $this->etiquette,
            'ville' => $this->ville,
            'arrondissement' => $this->arrondissement,
            'niveaux' => $this->niveaux,
            'horaires' => $this->horaires,
        ];
    }
}
