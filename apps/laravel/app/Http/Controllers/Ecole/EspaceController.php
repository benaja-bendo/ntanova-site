<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EspaceController extends Controller
{
    public function entree(Request $request, AccesEcoles $acces): View|RedirectResponse
    {
        $fonctions = $acces->fonctions($request->user());
        if ($fonctions->count() === 1) {
            $uniques = $fonctions->first();

            return $uniques->count() === 1 ? redirect()->to($uniques->first()['url']) : to_route('ecole.choisir', $fonctions->keys()->first());
        }

        return view('ecole.entree', ['ecoles' => $acces->etablissements($fonctions), 'fonctions' => $fonctions]);
    }

    public function choisir(Request $request, string $ecole, AccesEcoles $acces): View|RedirectResponse
    {
        $groupes = $acces->fonctions($request->user());
        $fonctions = $groupes->get($ecole);
        abort_if($fonctions === null, 404);
        if ($fonctions->count() === 1) {
            return redirect()->to($fonctions->first()['url']);
        }

        return view('ecole.choisir', ['fonctions' => $fonctions, 'ecole' => Institution::findOrFail($ecole), 'plusieursEcoles' => $groupes->count() > 1]);
    }

    public function espace(Request $request, string $mandat, PerimetreScolaire $perimetre): View
    {
        $compte = $request->user();
        $actif = SchoolMembership::query()->disponibles($compte)->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);

        $peutQuestions = SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions, $actif)->exists();

        return view('ecole.espace', [
            'mandat' => $actif, 'sitesScolaires' => $perimetre->sites($compte, $actif),
            'sitesFormations' => Campus::query()->publiques()->visiblesPar($compte, $actif, PermissionEcole::ProposerSite)->pluck('id'),
            'peutQuestions' => $peutQuestions,
            'questions' => $peutQuestions
                ? SchoolEnquiry::query()->pourDirection($actif)->whereNull('closed_at')->whereNull('answered_at')->count() : 0,
            'sitesArchives' => Campus::query()->visiblesPar($compte, $actif, PermissionEcole::GererArchives)->orderBy('label')->get(),
            'accords' => collect(RubriquePublique::cases())->map(fn ($section) => ['rubrique' => $section, 'sites' => Campus::query()->visiblesPar($compte, $actif, $section->permission())->orderBy('label')->get()]),
            'sites' => Campus::query()->visiblesPar($compte, $actif)->orderBy('label')->orderBy('id')->get(),
        ]);
    }
}
