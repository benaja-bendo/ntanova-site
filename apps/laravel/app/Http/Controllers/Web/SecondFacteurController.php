<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\SecondFacteurRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\CodeRefuse;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use App\Metier\Acces\SessionFermee;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** Le code à usage unique (TOTP) : la même session passe au niveau `aal2`. L'activation du facteur reste dans Astro. */
final class SecondFacteurController extends Controller
{
    public function create(Identite $identite): View|RedirectResponse
    {
        if ($identite->aPasseLeSecondFacteur()) {
            return redirect()->intended(route('compte'));
        }

        return view('connexion.code', ['identite' => $identite]);
    }

    public function store(SecondFacteurRequest $request, Identite $identite, Authentification $auth): RedirectResponse
    {
        try {
            $facteur = $request->filled('facteur') ? $request->string('facteur')->value() : (string) array_key_first($identite->secondsFacteurs);
            $ouverte = $auth->verifierLeCode($identite, $facteur, $request->string('code')->value());
        } catch (CodeRefuse|ServiceDIdentiteIndisponible $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        } catch (SessionFermee $e) {
            (new SessionDeLaPersonne($request->session()))->fermer();

            return redirect()->route('connexion')->with('statut', $e->getMessage());
        }
        (new SessionDeLaPersonne($request->session()))->garder($ouverte);
        $request->session()->regenerate(true);

        return redirect()->intended(route('compte'));
    }
}
