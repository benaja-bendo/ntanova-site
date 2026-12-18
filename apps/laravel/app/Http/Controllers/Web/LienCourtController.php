<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Http\RedirectResponse;

/** Le numéro seul (affiche, QR code) mène à l'adresse complète de la fiche. */
final class LienCourtController extends Controller
{
    public function __invoke(CataloguePublic $catalogue, string $numero): RedirectResponse
    {
        $fiche = $catalogue->parNumero($numero) ?? abort(404);

        return redirect()->route('ecoles.show', ['slug' => $fiche->slug, 'numero' => $fiche->numero], 301);
    }
}
