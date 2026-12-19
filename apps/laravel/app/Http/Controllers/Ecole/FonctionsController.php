<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\AdapterFonction;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdapterFonctionRequest;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FonctionsController extends Controller
{
    public function index(Request $request, string $mandat): View
    {
        $direction = SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)
            ->with(['institution', 'campus'])->findOrFail($mandat);
        $choix = $request->validate(['modele' => ['nullable', Rule::in(array_keys(SchoolFunction::MODELES))], 'fonction' => 'nullable|uuid', 'version' => 'nullable|integer|min:1']);
        $liste = SchoolFunction::query()->modifiables($direction);
        $fonctions = (clone $liste)->with('campus')->orderBy('name')->orderBy('id')->get();
        $fonction = isset($choix['fonction']) ? $liste->findOrFail($choix['fonction']) : null;
        $modele = $fonction->template ?? $choix['modele'] ?? 'lecture';
        $versions = $fonction ? DB::table('school_function_versions')->where('school_function_id', $fonction->id)->orderByDesc('revision')->get() : collect();
        $ancienne = isset($choix['version']) ? $versions->firstWhere('revision', (int) $choix['version']) : null;
        abort_if(isset($choix['version']) && ! $ancienne, 404);
        $nom = $ancienne->name ?? $fonction->name ?? SchoolFunction::MODELES[$modele]['nom'];
        $droits = $ancienne ? json_decode($ancienne->permissions, true, flags: JSON_THROW_ON_ERROR) : ($fonction->permissions ?? SchoolFunction::MODELES[$modele]['permissions']);
        $sites = Campus::query()->ouvert()->where('institution_id', $direction->institution_id)
            ->when($direction->campus_id, fn ($q) => $q->whereKey($direction->campus_id))->orderBy('label')->get();

        return view('ecole.fonctions', compact('direction', 'fonctions', 'fonction', 'modele', 'versions', 'ancienne', 'nom', 'droits', 'sites'));
    }

    public function adapter(AdapterFonctionRequest $request, string $mandat, AdapterFonction $action): View|RedirectResponse
    {
        $resultat = $action->handle($request->user(), $mandat, $request->validated());
        if ($request->validated('geste') === 'apercu') {
            return view('ecole.apercu-fonction', $resultat);
        }

        return redirect()->route('fonctions.index', [$mandat, 'fonction' => $resultat['fonction']])->with('status', 'Fonction enregistrée. Les accès concernés suivent la nouvelle version.');
    }
}
