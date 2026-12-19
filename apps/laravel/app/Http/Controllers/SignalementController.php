<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Http\Requests\NouveauSignalementRequest;
use App\Models\SchoolReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SignalementController extends Controller
{
    public function index(Request $request): View
    {
        return view('signalements', [
            'envoi' => Str::uuid(),
            'signalements' => SchoolReport::query()->where('author_id', $request->user()->id)
                ->whereIn('origin', ['particulier', 'direction'])->latest()->orderBy('id')->paginate(10),
        ]);
    }

    public function envoyer(NouveauSignalementRequest $request, RecevoirSignalement $action): RedirectResponse
    {
        $action->formulaire($request->user(), $request->validated());

        return redirect()->route('signalements.index')->with('status', 'Signalement reçu. Vous pouvez suivre son examen ici.');
    }

    public function reagir(Request $request, string $id, ExaminerSignalement $action): RedirectResponse
    {
        $champs = $request->validate(['geste' => 'required|in:retirer,repondre', 'revision' => 'required|integer|min:1', 'message' => 'required_if:geste,repondre|nullable|string|max:500']);
        $item = $action->handle($request->user(), $id, $champs, false);

        return redirect()->route($item->origin === 'relais' ? 'relais' : 'signalements.index')->with('status', 'Réponse enregistrée.');
    }
}
