<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\FicheResource;
use App\Metier\Annuaire\CataloguePublic;

final class LireFiche
{
    public function __invoke(CataloguePublic $catalogue, string $numero): FicheResource
    {
        $fiche = $catalogue->parNumero($numero);
        abort_if($fiche === null, 404);

        return new FicheResource($fiche);
    }
}
