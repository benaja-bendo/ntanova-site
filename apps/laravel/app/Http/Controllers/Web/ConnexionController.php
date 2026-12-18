<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConnexionRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\IdentifiantsRefuses;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Se connecter avec le compte Supabase (adresse et mot de passe), puis se déconnecter. */
final class ConnexionController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        // Une session encore vivante mène à son compte ; une session refusée est fermée ici, son message affiché.
        if (Auth::check()) {
            return redirect()->route('compte');
        }

        return view('connexion.create');
    }

    public function store(ConnexionRequest $request, Authentification $auth): RedirectResponse
    {
        try {
            $ouverte = $auth->connecter($request->string('courriel')->trim()->value(), $request->string('mot_de_passe')->value());
        } catch (IdentifiantsRefuses|ServiceDIdentiteIndisponible $e) {
            return back()->withInput($request->only('courriel'))->withErrors(['courriel' => $e->getMessage()]);
        }
        (new SessionDeLaPersonne($request->session()))->ouvrir($ouverte);

        return redirect()->intended(route('compte'));
    }

    public function destroy(Request $request, Authentification $auth): RedirectResponse
    {
        $session = new SessionDeLaPersonne($request->session());
        $ouverte = $session->courante();
        if ($ouverte !== null) {
            $auth->deconnecter($ouverte->acces);
        }
        $session->fermer();

        return redirect()->route('connexion')->with('statut', 'Vous êtes déconnecté.');
    }
}
