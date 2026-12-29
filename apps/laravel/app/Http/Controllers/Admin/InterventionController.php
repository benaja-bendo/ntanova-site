<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Support\AdressesEcole;
use App\Support\InterventionAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class InterventionController extends Controller
{
    public function ouvrir(Request $request, Campus $site): RedirectResponse
    {
        $champs = $request->validate([
            'motif' => ['nullable', 'string', 'max:300'],
            'destination' => ['nullable', 'in:espace,page'],
        ]);

        $intervention = InterventionAdmin::ouvrir($request, $request->user(), $site, $champs['motif'] ?? null);
        $mandat = InterventionAdmin::mandatVirtuel($intervention);

        $cible = ($champs['destination'] ?? 'espace') === 'page'
            ? AdressesEcole::maPage($site, $mandat)
            : AdressesEcole::espace($mandat, $site);

        return redirect()->to($cible);
    }

    public function quitter(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->peutEnInterne('entrer'), 403);

        $intervention = InterventionAdmin::quitter($request, $request->user());

        if ($intervention?->campus_id && Campus::query()->whereKey($intervention->campus_id)->exists()) {
            return to_route('admin.catalogue.site', $intervention->campus_id)
                ->with('status', 'Session d’intervention terminée. Te voici de retour dans le dossier de l’école.');
        }

        return to_route('admin.catalogue.index')
            ->with('status', 'Session d’intervention terminée.');
    }
}
