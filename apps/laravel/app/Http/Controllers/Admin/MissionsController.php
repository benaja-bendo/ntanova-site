<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Relais\GererMissions;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\RelayMission;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MissionsController extends Controller
{
    public function index(Request $request): View
    {
        $statut = $request->validate(['statut' => 'nullable|in:ouverte,terminee,impossible,annulee'])['statut'] ?? '';
        $missions = RelayMission::query()->with(['relais:id,name,email', 'campus.institution'])
            ->when($statut !== '', fn ($q) => $q->where('status', $statut))
            ->orderByRaw("case when status = 'ouverte' then 0 else 1 end")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(15)->appends(['statut' => $statut]);

        $relais = User::query()->whereHas('roles', fn ($r) => $r->where('name', 'relais')->where('guard_name', 'web'))
            ->orderBy('name')->get(['id', 'name', 'email']);
        $sites = Campus::query()->ouvert()->with('institution:id,name')->orderBy('public_number')->limit(100)->get();

        return view('admin.missions', compact('missions', 'relais', 'sites', 'statut'));
    }

    public function confier(Request $request, GererMissions $action): RedirectResponse
    {
        try {
            $action->confier($request->user(), $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.missions.index')->with('status', 'Mission confiée au relais.');
    }

    public function clore(Request $request, string $mission, GererMissions $action): RedirectResponse
    {
        $champs = $request->validate([
            'status' => 'required|in:terminee,impossible,annulee',
            'note' => 'nullable|string|max:500',
        ]);
        try {
            $action->clore($request->user(), $mission, $champs['status'], $champs['note'] ?? null);
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.missions.index')->with('status', 'Mission clôturée.');
    }
}
