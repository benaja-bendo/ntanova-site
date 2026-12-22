<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Actions\Recherche\TexteRecherche;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invitations\AnnulerInvitationRequest;
use App\Http\Requests\Invitations\InviterParAdministrationRequest;
use App\Http\Requests\Invitations\RenvoyerInvitationRequest;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InvitationController extends Controller
{
    public function index(Request $request): View
    {
        $champs = $request->validate([
            'recherche_ecole' => 'nullable|string|max:120',
            'recherche_inv' => 'nullable|string|max:120',
            'statut_inv' => ['nullable', Rule::in(array_map(fn (StatutInvitation $s): string => $s->value, StatutInvitation::cases()))],
            'institution_id' => 'nullable|uuid',
        ]);

        $rechercheEcole = trim((string) ($champs['recherche_ecole'] ?? ''));
        $rechercheInv = trim((string) ($champs['recherche_inv'] ?? ''));
        $statutInv = (string) ($champs['statut_inv'] ?? '');
        $ecoleSelectionneeId = (string) ($request->old('institution_id') ?? ($champs['institution_id'] ?? ''));

        $termeEcole = TexteRecherche::normaliser($rechercheEcole);
        $etablissements = Institution::query()
            ->with(['campuses' => fn ($sites) => $sites->ouvert()->orderBy('label')->orderBy('id')])
            ->when($termeEcole !== '', fn ($q) => $q->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$termeEcole])
                ->orWhereHas('campuses', fn ($s) => $s->ouvert()->whereRaw('strpos('.TexteRecherche::sql("coalesce(city,'') || ' ' || coalesce(label,'')").', ?) > 0', [$termeEcole])))
            ->orderBy('name')->orderBy('id')
            ->paginate(25, ['*'], 'page_ecole')->withQueryString();

        $ecoleSelectionnee = $ecoleSelectionneeId !== '' && Str::isUuid($ecoleSelectionneeId)
            ? Institution::query()->with(['campuses' => fn ($sites) => $sites->ouvert()->orderBy('label')->orderBy('id')])->find($ecoleSelectionneeId)
            : null;

        $termeInv = TexteRecherche::normaliser($rechercheInv);
        $invitations = SchoolInvitation::query()
            ->with(['institution', 'campus'])
            ->when($statutInv !== '', fn ($q) => $q->where('status', $statutInv))
            ->when($rechercheInv !== '', function ($q) use ($rechercheInv, $termeInv): void {
                $q->where(function ($choix) use ($rechercheInv, $termeInv): void {
                    $choix->where('email', 'ilike', '%'.$rechercheInv.'%');
                    if ($termeInv !== '') {
                        $choix->orWhereHas('institution', fn ($e) => $e->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$termeInv]));
                    }
                });
            })
            ->latest('created_at')->orderBy('id')
            ->paginate(15, ['*'], 'page_inv')->withQueryString();

        return view('admin.invitations', [
            'etablissements' => $etablissements,
            'ecoleSelectionnee' => $ecoleSelectionnee,
            'invitations' => $invitations,
            'rechercheEcole' => $rechercheEcole,
            'rechercheInv' => $rechercheInv,
            'statutInv' => $statutInv,
            'roles' => [RoleEcole::Directeur, RoleEcole::GestionnaireDePage],
            'canaux' => CanalVerification::cases(),
        ]);
    }

    public function store(InviterParAdministrationRequest $request, InviterDansUneEcole $inviter): RedirectResponse
    {
        $donnees = $request->validated();

        try {
            $inviter->handle(
                $request->user(),
                $donnees['email'],
                RoleEcole::from($donnees['role']),
                Institution::query()->findOrFail($donnees['institution_id']),
                isset($donnees['campus_id']) ? Campus::query()->findOrFail($donnees['campus_id']) : null,
                isset($donnees['verification_channel']) ? CanalVerification::from($donnees['verification_channel']) : null,
                $donnees['verified_on'] ?? null,
                $donnees['verification_note'] ?? null,
                administration: true,
            );
        } catch (InvitationImpossible $refus) {
            return back()->withInput()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('admin.invitations.index')->with('status', 'Invitation créée : le courrier part à l’adresse indiquée.');
    }

    public function annuler(AnnulerInvitationRequest $request, SchoolInvitation $invitation, AnnulerInvitation $annuler): RedirectResponse
    {
        try {
            $annuler->handle($invitation, $request->validated('motif'), $request->user());
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('admin.invitations.index')->with('status', 'Invitation annulée.');
    }

    public function renvoyer(RenvoyerInvitationRequest $request, SchoolInvitation $invitation, RenvoyerInvitation $renvoyer): RedirectResponse
    {
        try {
            $renvoyer->handle($invitation, $request->user(), $request->boolean('prolonger'));
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('admin.invitations.index')->with('status', 'Courrier renvoyé.');
    }
}
