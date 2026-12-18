<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FicheResource;
use App\Metier\Annuaire\CataloguePublic;

final class EcoleController extends Controller
{
    public function show(CataloguePublic $catalogue, string $numero): FicheResource
    {
        return new FicheResource($catalogue->parNumero($numero) ?? abort(404));
    }
}
