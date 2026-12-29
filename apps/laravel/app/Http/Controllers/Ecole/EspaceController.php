<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Ecoles\AccueilEcole;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\InterventionAdmin;
use App\Support\Navigation\MenuEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EspaceController extends Controller
{
    public function portail(Request $request): View|RedirectResponse
    {
        if ($request->user() !== null && $request->user()->hasVerifiedEmail()) {
            return to_route('ecole.entree');
        }

        return view('ecole.portail');
    }

    public function entree(Request $request, AccesEcoles $acces): View|RedirectResponse
    {
        $fonctions = $acces->fonctions($request->user());
        if ($fonctions->count() === 1) {
            $uniques = $fonctions->first();

            return $uniques->count() === 1 ? redirect()->to($uniques->first()['url']) : to_route('ecole.choisir', $fonctions->keys()->first());
        }

        return view('ecole.entree', ['ecoles' => $acces->etablissements($fonctions, true), 'fonctions' => $fonctions]);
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

    public function espaceSite(Request $request, string $numero, ResoudreMandatSite $resolution, AccueilEcole $accueil): View
    {
        $mandatSouhaite = $request->query('mandat');
        [, $actif] = $resolution->pourEspace($request->user(), $numero, is_string($mandatSouhaite) ? $mandatSouhaite : null);

        return view('ecole.espace', $accueil->pour($request->user(), $actif));
    }

    public function espace(Request $request, string $mandat, AccueilEcole $accueil): View|RedirectResponse
    {
        if ($intervention = InterventionAdmin::parIdPour($request->user(), $mandat, $request)) {
            $actif = InterventionAdmin::mandatVirtuel($intervention);
            if (AdressesEcole::siteReference($actif) !== null) {
                return redirect()->to(AdressesEcole::espace($actif));
            }

            return view('ecole.espace', $accueil->pour($request->user(), $actif));
        }

        $actif = SchoolMembership::query()->disponibles($request->user())->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);
        if (AdressesEcole::siteReference($actif) !== null) {
            return redirect()->to(AdressesEcole::espace($actif));
        }

        return view('ecole.espace', $accueil->pour($request->user(), $actif));
    }

    public function plusSite(Request $request, string $numero, ResoudreMandatSite $resolution, PerimetreScolaire $perimetre): View
    {
        $mandatSouhaite = $request->query('mandat');
        [, $actif] = $resolution->pourEspace($request->user(), $numero, is_string($mandatSouhaite) ? $mandatSouhaite : null);

        return $this->vuePlus($request, $actif, $perimetre);
    }

    public function plus(Request $request, string $mandat, PerimetreScolaire $perimetre): View|RedirectResponse
    {
        if ($intervention = InterventionAdmin::parIdPour($request->user(), $mandat, $request)) {
            $actif = InterventionAdmin::mandatVirtuel($intervention);
            $site = AdressesEcole::siteReference($actif);

            return $site !== null
                ? redirect()->to(AdressesEcole::menu($actif, $site)['plus'])
                : $this->vuePlus($request, $actif, $perimetre);
        }

        $actif = SchoolMembership::query()->disponibles($request->user())->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);
        $site = AdressesEcole::siteReference($actif);

        return $site !== null
            ? redirect()->to(AdressesEcole::menu($actif, $site)['plus'])
            : $this->vuePlus($request, $actif, $perimetre);
    }

    /** Tout ce que cette fonction peut ouvrir et que les quatre premières entrées ne montrent pas. */
    private function vuePlus(Request $request, SchoolMembership $actif, PerimetreScolaire $perimetre): View
    {
        $compte = $request->user();
        $page = MenuEcole::siteDeLaPage($request, $compte, $actif);
        $ouverts = fn (PermissionEcole $geste) => Campus::query()->visiblesPar($compte, $actif, $geste)->orderBy('label')->orderBy('id')->get();

        return view('ecole.plus', [
            'mandat' => $actif,
            'page' => $page,
            'plusieursSites' => Campus::query()->visiblesPar($compte, $actif)->count() > 1,
            'directeur' => $actif->role === RoleEcole::Directeur,
            'accords' => collect(RubriquePublique::cases())->mapWithKeys(fn (RubriquePublique $section): array => [$section->value => $ouverts($section->permission())])->filter->isNotEmpty(),
            'dossiers' => $perimetre->sites($compte, $actif),
            'archives' => $ouverts(PermissionEcole::GererArchives),
            'affectations' => $ouverts(PermissionEcole::AffecterProfesseur),
        ]);
    }
}
