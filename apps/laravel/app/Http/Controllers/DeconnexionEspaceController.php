<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class DeconnexionEspaceController extends Controller
{
    /** L'événement Logout révoque la connexion de ce navigateur, quel que soit l'hôte de départ. */
    public function __invoke(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('accueil', [], 303);
    }
}
