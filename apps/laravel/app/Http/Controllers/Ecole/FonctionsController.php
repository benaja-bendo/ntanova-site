<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\AdapterFonction;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdapterFonctionRequest;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FonctionsController extends Controller
{
    public function __construct(private ResoudreMandatSite $resolution) {}

    public function index(Request $request): View|RedirectResponse
    {
        $direction = $this->direction($request);
        $choix = $request->validate(['modele' => ['nullable', Rule::in(array_keys(SchoolFunction::MODELES))], 'fonction' => 'nullable|uuid', 'version' => 'nullable|integer|min:1']);
        $liste = SchoolFunction::query()->modifiables($direction);
        $fonctions = (clone $liste)->with('campus')->orderBy('name')->orderBy('id')->get()
            // Ce qu'une invitation a préparé toute seule n'a pas été composé ici.
            ->reject(fn (SchoolFunction $f): bool => $f->estLeModele());
        $fonction = isset($choix['fonction']) ? $liste->findOrFail($choix['fonction']) : null;
        $modele = $fonction->template ?? $choix['modele'] ?? 'lecture';
        $versions = $fonction ? DB::table('school_function_versions')->where('school_function_id', $fonction->id)->orderByDesc('revision')->get() : collect();
        $ancienne = isset($choix['version']) ? $versions->firstWhere('revision', (int) $choix['version']) : null;
        abort_if(isset($choix['version']) && ! $ancienne, 404);
        if ($request->route('numero') === null && AdressesEcole::siteReference($direction) !== null) {
            return redirect()->to(AdressesEcole::fonctions($direction, array_filter($choix, fn (mixed $v): bool => $v !== null)));
        }
        $nom = $ancienne->name ?? $fonction->name ?? SchoolFunction::MODELES[$modele]['nom'];
        $droits = $ancienne ? json_decode($ancienne->permissions, true, flags: JSON_THROW_ON_ERROR) : ($fonction->permissions ?? SchoolFunction::MODELES[$modele]['permissions']);
        $sites = Campus::query()->ouvert()->where('institution_id', $direction->institution_id)
            ->when($direction->campus_id, fn ($q) => $q->whereKey($direction->campus_id))->orderBy('label')->get();

        return view('ecole.fonctions', compact('direction', 'fonctions', 'fonction', 'modele', 'versions', 'ancienne', 'nom', 'droits', 'sites'));
    }

    public function adapter(AdapterFonctionRequest $request, AdapterFonction $action): View|RedirectResponse
    {
        $direction = $this->direction($request);
        $resultat = $action->handle($request->user(), $direction->id, $request->validated());
        if ($request->validated('geste') === 'apercu') {
            return view('ecole.apercu-fonction', $resultat);
        }

        return redirect()->to(AdressesEcole::fonctions($direction, ['fonction' => $resultat['fonction']]))
            ->with('status', 'Accès enregistré. Les personnes qui l’ont déjà suivent ce changement.');
    }

    private function direction(Request $request): SchoolMembership
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [, $direction] = $this->resolution->pourDirection(
                $request->user(),
                $numero,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
                false,
            );

            return $direction;
        }

        return SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)
            ->with(['institution', 'campus'])->findOrFail((string) $request->route('mandat'));
    }
}
