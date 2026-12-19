<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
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

class InvitationController extends Controller
{
    public function index(): View
    {
        return view('admin.invitations', [
            'etablissements' => Institution::query()->with(['campuses' => fn ($sites) => $sites->active()->orderBy('label')])->orderBy('name')->get(),
            'invitations' => SchoolInvitation::query()->with(['institution', 'campus'])->latest()->limit(100)->get(),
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
