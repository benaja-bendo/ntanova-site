<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Assistance\ExpliquerAcces;
use App\Actions\Assistance\SuivreDifficulte;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Models\AccessCase;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AssistanceController extends Controller
{
    private const SANS_DEMARCHE = 'Choisis la prochaine démarche avant de répondre.';

    public function __construct(private ResoudreMandatSite $resolution) {}

    public function index(Request $request): View|RedirectResponse
    {
        $acteur = $request->user();
        $direction = $this->direction($request);
        if ($direction && $request->route('numero') === null && AdressesEcole::siteReference($direction) !== null) {
            return redirect()->to(AdressesEcole::difficultes($direction));
        }

        $file = $direction ? 'direction' : $this->file($request);
        $demandes = AccessCase::query()->dansLaFile($file)->whereIn('status', AccessCase::OUVERTES)
            ->where('user_id', '!=', $acteur->id)->when($direction, fn ($q) => $q->pourDirection($direction))
            ->with('user:id,name')->orderBy('id')->paginate(20);
        $nommer = $direction !== null || $acteur->peutEnInterne('acces');

        return view('admin.assistance', compact('demandes', 'file', 'direction', 'nommer'));
    }

    public function consulter(Request $request, string $id, ExpliquerAcces $aide): View
    {
        $file = $this->file($request);
        $cas = AccessCase::query()->dansLaFile($file)->whereIn('status', AccessCase::OUVERTES)
            ->where('user_id', '!=', $request->user()->id)->findOrFail($id);
        $cas->tracer($request->user(), 'consulter');

        return view('admin.diagnostic', ['cas' => $cas, 'file' => $file, 'messages' => $aide->diagnostic($cas),
            'personne' => $request->user()->peutEnInterne('acces') ? $cas->user : null]);
    }

    public function traiter(Request $request, SuivreDifficulte $action, string $id): RedirectResponse
    {
        $file = $this->file($request);
        $champs = $request->validate(['geste' => 'required|in:acces,direction,repondre', 'revision' => 'required|integer|min:1', 'reponse' => 'required_if:geste,repondre|nullable|string|max:50'],
            ['reponse.required_if' => self::SANS_DEMARCHE]);
        $action->agir($request->user(), $id, $champs, $file);

        return to_route('aide.'.$file.'.index')->with('status', 'Demande mise à jour.');
    }

    public function repondre(Request $request, SuivreDifficulte $action): RedirectResponse
    {
        $direction = $this->direction($request);
        abort_if($direction === null, 404);
        $id = (string) $request->route('id');
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'reponse' => 'required|string|max:50'], ['reponse.required' => self::SANS_DEMARCHE]);
        $action->agir($request->user(), $id, [...$champs, 'geste' => 'repondre'], 'direction', $direction->id);

        return redirect()->to(AdressesEcole::difficultes($direction))->with('status', 'Réponse enregistrée.');
    }

    private function direction(Request $request): ?SchoolMembership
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

        $mandat = $request->route('mandat');
        if (! is_string($mandat)) {
            return null;
        }

        return SchoolMembership::query()->disponibles($request->user())
            ->where('role', RoleEcole::Directeur)
            ->with(['institution', 'campus'])
            ->findOrFail($mandat);
    }

    private function file(Request $request): string
    {
        return $request->routeIs('aide.assistance.*') ? 'assistance' : 'acces';
    }
}
