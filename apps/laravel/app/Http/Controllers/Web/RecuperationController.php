<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Acces\DemanderRecuperation;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecuperationRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\SecuriteDuCompte;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

final class RecuperationController extends Controller
{
    public function create(): View
    {
        return view('securite.recuperation');
    }

    public function store(RecuperationRequest $r, DemanderRecuperation $action): RedirectResponse
    {
        $courriel = mb_strtolower($r->string('courriel')->value());
        $action->handle($courriel);

        return redirect()->route('recuperation.edit')->withInput(['courriel' => $courriel])->with('statut', 'Si cette adresse possède un mot de passe NTanova, un code lui sera envoyé. Vérifiez aussi vos courriers indésirables.');
    }

    public function edit(): View
    {
        return view('securite.recuperation');
    }

    public function update(RecuperationRequest $r, SecuriteDuCompte $comptes): RedirectResponse
    {
        if (! $comptes->changerMotDePasse(mb_strtolower($r->string('courriel')->value()), strtolower($r->string('code')->value()), $r->string('mot_de_passe')->value())) {
            return redirect()->route('recuperation.edit')->withInput($r->only('courriel'))->withErrors(['code' => 'Ce code est incorrect, expiré ou déjà utilisé.']);
        }
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', 'Mot de passe modifié. Toutes les sessions ont été fermées. Vos appareils de vérification restent actifs.');
    }
}
