<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Scolarite\AffecterProfesseur;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AffectationRequest;
use App\Models\AcademicGroup;
use App\Models\TeachingAssignment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AffectationController extends Controller
{
    public function index(Request $request, string $mandat, string $site, PerimetreScolaire $perimetre): View
    {
        [$direction,$lieu] = $perimetre->exiger($request->user(), $mandat, $site, PermissionEcole::AffecterProfesseur);

        return view('enseignement.equipe', [
            'mandat' => $direction, 'site' => $lieu,
            'groupes' => AcademicGroup::query()->where('campus_id', $site)->orderByDesc('school_year')->orderBy('program')->orderBy('label')->get(),
            'affectations' => TeachingAssignment::query()->whereHas('groupe', fn ($g) => $g->where('campus_id', $site))
                ->with(['user:id,name,email', 'groupe'])->orderByDesc('id')->paginate(10),
        ]);
    }

    public function inviter(AffectationRequest $request, string $mandat, string $site, AffecterProfesseur $action): RedirectResponse
    {
        $action->proposer($request->user(), $mandat, $site, $request->validated());

        return back()->with('status', 'Invitation disponible dans le compte du professeur.');
    }

    public function retirer(Request $request, string $mandat, string $site, string $cours, AffecterProfesseur $action): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'confirmation' => 'accepted']);
        $action->retirer($request->user(), $mandat, $site, $cours, (int) $champs['revision']);

        return back()->with('status', 'Accès à ce cours retiré.');
    }
}
