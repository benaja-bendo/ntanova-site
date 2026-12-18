<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Metier\Annuaire\FichePublique;
use App\Metier\Annuaire\Horaire;
use App\Metier\Annuaire\Niveau;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat : contrats/http/fiche-publique.ts. Toute nouvelle donnée publiée doit y être revue explicitement.
 *
 * @mixin FichePublique
 */
final class FicheResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'numero' => $this->numero,
            'chemin' => route('ecoles.show', ['slug' => $this->slug, 'numero' => $this->numero], false),
            'nom' => $this->nom,
            'etiquette' => $this->etiquette,
            'ville' => $this->ville,
            'arrondissement' => $this->arrondissement,
            'niveaux' => array_map(fn (Niveau $niveau) => $niveau->value, $this->niveaux),
            'horaires' => array_map(fn (Horaire $horaire) => $horaire->value, $this->horaires),
        ];
    }
}
