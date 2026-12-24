<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Recherche\TexteRecherche;
use App\Actions\Relais\GererMissions;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\RelayMission;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MissionsController extends Controller
{
    public function index(Request $request): View
    {
        $champs = $request->validate([
            'statut' => 'nullable|in:ouverte,terminee,impossible,annulee',
            'recherche_site' => 'nullable|string|max:120',
            'campus_id' => 'nullable|uuid',
        ]);
        $statut = (string) ($champs['statut'] ?? '');
        $rechercheSite = trim((string) ($champs['recherche_site'] ?? ''));
        $siteSelectionneId = (string) ($request->old('campus_id') ?? ($champs['campus_id'] ?? ''));

        $missions = RelayMission::query()->with(['relais:id,name,email', 'campus.institution'])
            ->when($statut !== '', fn ($q) => $q->where('status', $statut))
            ->orderByRaw("case when status = 'ouverte' then 0 else 1 end")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(15)->withQueryString();

        $relais = User::query()->whereHas('roles', fn ($r) => $r->where('name', 'relais')->where('guard_name', 'web'))
            ->orderBy('name')->get(['id', 'name', 'email']);

        $terme = TexteRecherche::normaliser($rechercheSite);
        $sites = Campus::query()->ouvert()->with('institution:id,name')
            ->when($rechercheSite !== '', function ($q) use ($rechercheSite, $terme): void {
                $q->where(function ($choix) use ($rechercheSite, $terme): void {
                    if (($numero = TexteRecherche::numero($rechercheSite)) !== null) {
                        $choix->whereRaw('public_number::text = ?', [$numero]);
                    }
                    if ($terme !== '') {
                        $choix->orWhereRaw('strpos('.TexteRecherche::sql("coalesce(city,'') || ' ' || coalesce(district,'') || ' ' || coalesce(label,'')").', ?) > 0', [$terme])
                            ->orWhereHas('institution', fn ($ecole) => $ecole->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$terme]));
                    }
                });
            })
            ->orderByRaw('public_number is null, public_number asc')
            ->orderBy('id')
            ->paginate(20, ['*'], 'page_site')->withQueryString();

        $siteSelectionne = $siteSelectionneId !== '' && Str::isUuid($siteSelectionneId)
            ? Campus::query()->ouvert()->with('institution:id,name')->find($siteSelectionneId)
            : null;

        return view('admin.missions', compact('missions', 'relais', 'sites', 'statut', 'rechercheSite', 'siteSelectionne'));
    }

    public function confier(Request $request, GererMissions $action): RedirectResponse
    {
        try {
            $action->confier($request->user(), $request->post());
        } catch (ValidationException $erreur) {
            return back()->withInput()->withErrors($erreur->validator);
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
