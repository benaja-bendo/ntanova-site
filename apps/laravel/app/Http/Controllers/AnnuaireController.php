<?php

namespace App\Http\Controllers;

use App\Actions\Pages\ConfirmerFiche;
use App\Models\Campus;
use App\Models\PageProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class AnnuaireController extends Controller
{
    public function index(): View
    {
        $sites = Campus::query()->publiques()->with('institution:id,name')
            ->select(['institution_id', 'label', 'public_number', 'public_slug'])->orderBy('public_number')->paginate(24);

        return view('annuaire', ['sites' => $sites]);
    }

    public function fiche(string $slug, string $numero, ConfirmerFiche $confirmation): View
    {
        $site = Campus::query()->publiques()->with('institution:id,name')
            ->where('public_number', $numero)->where('public_slug', $slug)->firstOrFail();

        return view('fiche', [
            ...$confirmation->presentation($site),
            'nom' => $site->institution->name,
            'libelle' => $site->label,
            'numero' => $site->public_number,
            'version' => $site->page_version,
            'horaires' => implode(' ', $site->shifts),
            'texte' => PageProposal::libelle($site->shifts),
        ]);
    }

    public function lienCourt(string $numero): RedirectResponse
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->firstOrFail();

        return redirect()->to($site->adressePublique().'/');
    }
}
