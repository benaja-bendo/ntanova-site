<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Recherche\TexteRecherche;
use App\Http\Controllers\Controller;
use App\Http\Requests\NouveauSignalementRequest;
use App\Models\Institution;
use App\Models\SchoolReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SignalementController extends Controller
{
    public function index(): View
    {
        return view('admin.signalements', [
            'envoi' => Str::uuid(),
            'signalements' => SchoolReport::query()->whereIn('status', ['soumis', 'examen', 'precision'])->oldest()->orderBy('id')->paginate(15),
        ]);
    }

    public function creer(NouveauSignalementRequest $request, RecevoirSignalement $action): RedirectResponse
    {
        $item = $action->formulaire($request->user(), $request->validated(), true);

        return redirect()->route('admin.signalements.examiner', $item);
    }

    public function examiner(Request $request, string $id): View
    {
        $item = SchoolReport::query()->findOrFail($id);
        abort_if($item->author_id === $request->user()->id && $item->origin !== 'administration', 403);
        $original = $enseigneReprise = null;
        if ($item->origin === 'relais') {
            $item->load('photos');
            $reference = $item->evidence['corrigeReleveId'] ?? null;
            if (($item->evidence['type'] ?? null) === 'correction' && Str::isUuid($reference)) {
                $original = SchoolReport::query()->where('origin', 'relais')->where('author_id', $item->author_id)
                    ->where('request_id', $reference)->first(['id', 'school_name', 'status']);
                if (! $original) {
                    $enseigneReprise = DB::table('field_submissions')->where('relay_id', $item->author_id)
                        ->where('id', $reference)->value('sign_name');
                }
            }
            if ($request->user()->roles()->whereIn('name', ['administrateur', 'fondateur'])->where('guard_name', 'web')->exists()) {
                $item->load('contacts');
            }
        }
        $recherche = $request->validate(['nom' => 'nullable|string|max:200'])['nom'] ?? $item->school_name;
        $normalise = TexteRecherche::normaliser((string) $recherche);
        $mots = collect(explode(' ', $normalise))->filter(fn (string $mot): bool => mb_strlen($mot) > 2)->take(6);
        $ecoles = Institution::query()->with(['campuses' => fn ($q) => $q->orderBy('label')])->withCount([
            'memberships as mandats_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
            'titres as promoteurs_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
        ])
            ->where(function ($query) use ($mots, $normalise): void {
                $colonne = TexteRecherche::sql('name');
                foreach ($mots->isEmpty() ? [$normalise] : $mots as $mot) {
                    if ($mot !== '') {
                        $query->orWhereRaw("strpos($colonne, ?) > 0", [$mot]);
                    }
                }
            })->orderBy('name')->orderBy('id')->paginate(15)->withQueryString();

        return view('admin.signalement', compact('item', 'ecoles', 'recherche', 'original', 'enseigneReprise'));
    }

    public function decider(Request $request, string $id, ExaminerSignalement $action): RedirectResponse
    {
        $champs = $request->validate([
            'revision' => 'required|integer|min:1', 'geste' => 'required|in:preciser,refuser,examen,creer,ajouter,rattacher',
            'message' => 'required|string|max:500', 'nom' => 'required_if:geste,creer|nullable|string|max:200',
            'type' => ['required_if:geste,creer', 'nullable', Rule::in(array_keys(SchoolReport::TYPES))],
            'ville' => 'required_if:geste,ajouter,creer|nullable|string|max:120', 'quartier' => 'nullable|string|max:120',
            'libelle' => 'nullable|string|max:120', 'site' => 'required_if:geste,rattacher|nullable|uuid', 'ecole' => 'required_if:geste,ajouter|nullable|uuid',
            'compare' => 'required_if:geste,creer,ajouter,rattacher|sometimes|accepted', 'portee' => 'sometimes|accepted',
            'crediter_relais' => 'sometimes|boolean', 'montant_relais' => 'sometimes|nullable|integer|min:1|max:1000000',
        ]);
        $action->handle($request->user(), $id, $champs, true);

        return redirect()->route('admin.signalements.index')->with('status', 'Décision enregistrée. Aucun mandat créé.');
    }
}
