<?php

namespace App\Http\Controllers;

use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\LieuxPublics;
use App\Models\Campus;
use App\Support\AdressesPubliques;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AncienAnnuaireController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $choix = Criteres::depuis($request)->valeurs;
        $choix = match ($request->path()) {
            'carte' => [...$choix, 'vue' => 'carte'],
            'autour-de-moi' => ['autour' => 3],
            default => $choix,
        };

        return redirect()->to(AdressesPubliques::annuaire($choix), 301);
    }

    public function formation(string $facette, string $valeur): RedirectResponse
    {
        abort_unless(isset(Criteres::FACETTES[$facette]) || $facette === 'cycle', 404);

        return redirect()->to(AdressesPubliques::annuaire([$facette => $valeur]), 301);
    }

    public function carte(string $ville, string $secteur, LieuxPublics $localites): RedirectResponse
    {
        $lieu = $localites->tous()[$ville.'/'.$secteur] ?? null;
        abort_unless($lieu !== null, 404);

        return redirect()->to(AdressesPubliques::absolue($lieu['lien']), 301);
    }

    public function photos(string $slug, string $numero): RedirectResponse
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->where('public_slug', $slug)->firstOrFail();

        return redirect()->to($site->adressePublique().'/#photos', 301);
    }
}
