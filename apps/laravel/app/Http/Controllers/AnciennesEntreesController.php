<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

final class AnciennesEntreesController extends Controller
{
    /** Le fragment explicite empêche Chrome de reporter un ancien jeton d'invitation sur l'autre hôte. */
    public function ecole(): RedirectResponse
    {
        return redirect()->away(route('ecole.entree').'#accueil');
    }

    public function relais(): RedirectResponse
    {
        return redirect()->away(route('relais').'#accueil');
    }

    public function compte(): RedirectResponse
    {
        return redirect()->to(route('mon-compte').'#invitations');
    }
}
