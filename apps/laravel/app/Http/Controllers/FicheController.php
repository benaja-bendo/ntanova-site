<?php

namespace App\Http\Controllers;

use App\Actions\Pages\PresenterSite;
use App\Enums\MesureTrafic;
use App\Models\Campus;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class FicheController extends Controller
{
    public function fiche(Request $request, string $slug, string $numero, PresenterSite $presentation): View|RedirectResponse
    {
        $site = Campus::query()->publiques()->with('institution')
            ->where('public_number', $numero)->where('public_slug', $slug)->first();
        if (! $site) {
            return $this->ancienneAdresse($request, $slug.'-'.$numero);
        }

        $request->attributes->set('mesure_trafic', [MesureTrafic::VisiteFiche, $site->id]);

        return view('fiche', $presentation->handle($site, $this->selection($request)));
    }

    public function lienCourt(Request $request, string $numero): RedirectResponse
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->first();

        return $site ? $this->rediriger($site, $request, 302) : $this->ancienneAdresse($request, $numero);
    }

    public function ancienneAdresse(Request $request, string $chemin): RedirectResponse
    {
        $site = Campus::query()->publiques()
            ->whereIn('id', fn ($query) => $query->from('campus_aliases')
                ->select('campus_id')->where('address_path', $chemin))->firstOrFail();

        return $this->rediriger($site, $request);
    }

    public function rediriger(Campus $site, Request $request, int $statut = 301): RedirectResponse
    {
        $parametres = Arr::query($this->selection($request));

        return redirect()->to($site->adressePublique().'/'.($parametres ? '?'.$parametres : ''), $statut);
    }

    /** @return array<string,string> */
    private function selection(Request $request): array
    {
        $choix = Arr::only($request->query(), ['formation', 'groupe', 'classe']);
        foreach ($choix as $valeur) {
            abort_unless(is_string($valeur) && preg_match('/^[a-z0-9_-]{1,80}$/D', $valeur), 400);
        }

        return $choix;
    }
}
