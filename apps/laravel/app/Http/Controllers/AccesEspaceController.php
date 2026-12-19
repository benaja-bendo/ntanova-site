<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

final class AccesEspaceController extends Controller
{
    /** La destination est nommée au serveur, y compris au retour du courrier de confirmation. */
    public function __invoke(string $espace): RedirectResponse
    {
        return redirect()->route(match ($espace) {
            'ecole' => 'ecole.entree',
            'relais' => 'relais',
            default => abort(404),
        });
    }
}
