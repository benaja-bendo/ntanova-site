<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\MotDePasseActuel;
use App\Actions\Identite\FermerCompte;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FermetureCompteController extends Controller
{
    use MotDePasseActuel;

    public function __construct(private FermerCompte $fermeture) {}

    public function preparer(Request $request): View
    {
        $compte = $request->user();

        return view('mon-compte.fermer', ['personne' => $compte, 'directions' => $this->fermeture->directionsSeules($compte), 'travail' => $this->fermeture->travailEnCours($compte)]);
    }

    public function fermer(Request $request): RedirectResponse
    {
        $compte = $request->user();
        $request->validate(['confirmation' => 'accepted'] + ($compte->password === null ? [] : ['mot_de_passe' => $this->motDePasseActuel($compte)]), [
            'confirmation.accepted' => 'Cochez la case pour confirmer.', 'mot_de_passe.required' => 'Saisissez votre mot de passe actuel.',
        ]);

        return $this->fermeture->fermer($compte) ? to_route('compte.ferme') : to_route('mon-compte.fermer');
    }

    public function ferme(Request $request): View|RedirectResponse
    {
        $compte = $request->user();

        return $compte->closed_at ? view('mon-compte.ferme', ['effacement' => FermerCompte::effacementLe($compte)]) : to_route('mon-compte');
    }

    public function rouvrir(Request $request): RedirectResponse
    {
        $this->fermeture->rouvrir($request->user());

        return to_route('mon-compte')->with('status', 'Votre compte est rouvert. Pour revenir dans une école, demandez-lui un nouvel accès.');
    }
}
