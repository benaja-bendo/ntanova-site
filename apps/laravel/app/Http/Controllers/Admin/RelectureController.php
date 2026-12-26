<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\TraiterProposition;
use App\Http\Controllers\Controller;
use App\Models\PageProposal;
use App\Support\Demandes\QuiAgit;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RelectureController extends Controller
{
    public function index(Request $request): View
    {
        $traitee = PageProposal::query()->with('campus.institution')->find($request->session()->get(MessageDeSuivi::TRAITEE));

        $propositions = PageProposal::query()->whereKeyNot($traitee?->id)->with('campus.institution')->whereHas('campus', fn ($query) => $query->active())
            ->whereIn('status', PageProposal::EN_COURS)->where('author_id', '!=', $request->user()->id)
            ->oldest()->orderBy('id')->paginate(15);

        return view('admin.relecture', [
            'traitee' => $traitee,
            'reste' => $propositions->total(),
            'propositions' => $propositions,
            'droits' => QuiAgit::droits($request->user()->gestesInternes()),
        ]);
    }

    public function agir(Request $request, string $proposition, TraiterProposition $traiter): RedirectResponse
    {
        if (in_array($request->input('geste'), ['approuver', 'refuser'], true)) {
            abort_unless($request->user()->peutEnInterne('decider'), 403);
        }
        $champs = $request->validate(['geste' => 'required|in:preciser,approuver,refuser', 'revision' => 'required|integer|min:1', 'message' => 'nullable|string']);
        try {
            $traiter->handle($request->user(), $proposition, $champs['geste'], (int) $champs['revision'], $champs['message'] ?? null);
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator)->withInput(['demande' => $proposition] + array_filter($request->only(['geste', 'message']), is_string(...)));
        }

        $item = PageProposal::query()->findOrFail($proposition);
        [$message, $ancre] = $champs['geste'] === 'approuver'
            ? MessageDeSuivi::apresAccord($item, $item->campus, $request->user())
            : [MessageDeSuivi::apresGeste($champs['geste'], false), ''];

        return redirect(route('admin.relecture').$ancre)->with('status', $message)->with(MessageDeSuivi::TRAITEE, $champs['geste'] === 'refuser' ? $proposition : null);
    }
}
