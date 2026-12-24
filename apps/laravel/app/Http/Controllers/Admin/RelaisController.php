<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Relais\GererCandidature;
use App\Http\Controllers\Controller;
use App\Http\Requests\CandidatureRequest;
use App\Models\RelayApplication;
use App\Models\User;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RelaisController extends Controller
{
    public function index(Request $request): View
    {
        $visee = Place::visee($request, 'candidatures');

        return view('admin.relais', ['visee' => $visee, 'existants' => User::query()->whereHas('roles', fn ($r) => $r->where('name', 'relais')->where('guard_name', 'web'))->whereNotIn('id', RelayApplication::query()
            ->whereIn('status', ['attente', 'acceptee'])->select('user_id'))->orderBy('id')->paginate(10, ['*'], 'anciens'),
            'demandes' => RelayApplication::query()->with('user')
                ->whereIn('status', ['attente', 'acceptee', 'suspendue'])
                ->when($visee, fn ($q) => $q->orderByRaw('case when id::text = ? then 0 else 1 end', [$visee]))
                ->orderByRaw("case when status='attente' then 0 else 1 end")->orderByDesc('id')->paginate(20)]);
    }

    public function suspendre(Request $request, string $compte, GererCandidature $action): RedirectResponse
    {
        $champs = $request->validate(['message' => 'required|string|max:300']);
        $action->suspendreExistant($request->user(), $compte, $champs['message']);

        return back()->with('status', 'Collecte suspendue.');
    }

    public function traiter(CandidatureRequest $request, string $demande, GererCandidature $action): RedirectResponse
    {
        $action->traiter($request->user(), $demande, $request->validated('geste'), $request->integer('revision'), $request->validated('message'));

        return back()->with('status', 'Décision enregistrée.');
    }
}
