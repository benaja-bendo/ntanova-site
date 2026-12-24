<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\TraiterProposition;
use App\Http\Controllers\Controller;
use App\Models\PageProposal;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RelectureController extends Controller
{
    public function index(Request $request): View
    {
        return view('admin.relecture', [
            'propositions' => PageProposal::query()->with('campus.institution')->whereHas('campus', fn ($query) => $query->active())
                ->whereIn('status', PageProposal::EN_COURS)->where('author_id', '!=', $request->user()->id)
                ->oldest()->orderBy('id')->paginate(15),
            'decision' => $request->user()->peutEnInterne('decider'),
            'publication' => $request->user()->peutEnInterne('publier'),
        ]);
    }

    public function agir(Request $request, string $proposition, TraiterProposition $traiter): RedirectResponse
    {
        if (in_array($request->input('geste'), ['approuver', 'refuser'], true)) {
            abort_unless($request->user()->peutEnInterne('decider'), 403);
        }
        $champs = $request->validate(['geste' => 'required|in:preciser,approuver,refuser', 'revision' => 'required|integer|min:1', 'message' => 'nullable|string|max:500']);
        $traiter->handle($request->user(), $proposition, $champs['geste'], (int) $champs['revision'], $champs['message'] ?? null);

        $item = PageProposal::query()->findOrFail($proposition);
        [$message, $ancre] = $champs['geste'] === 'approuver'
            ? MessageDeSuivi::apresAccord($item, $item->campus, $request->user(), 'Publier les horaires')
            : [MessageDeSuivi::apresGeste($champs['geste'], false), ''];

        return redirect(route('admin.relecture').$ancre)->with('status', $message);
    }
}
