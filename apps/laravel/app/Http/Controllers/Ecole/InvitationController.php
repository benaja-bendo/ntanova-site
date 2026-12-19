<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invitations\AnnulerInvitationRequest;
use App\Http\Requests\Invitations\InviterParDirecteurRequest;
use App\Http\Requests\Invitations\RenvoyerInvitationRequest;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class InvitationController extends Controller
{
    public function index(Request $request): View
    {
        $directeur = $request->user();

        return view('ecole.invitations', [
            'mandat' => $request->attributes->get('mandat'),
            'sites' => Campus::query()->directedBy($directeur, $request->attributes->get('mandat'))->with('institution')->get()->sortBy(fn (Campus $site) => $site->institution->name.' '.$site->displayName()),
            'invitations' => SchoolInvitation::query()->managedBy($directeur, $request->attributes->get('mandat'))->with(['institution', 'campus'])->latest()->limit(100)->get(),
        ]);
    }

    public function store(InviterParDirecteurRequest $request, InviterDansUneEcole $inviter): RedirectResponse
    {
        $site = Campus::query()->with('institution')->findOrFail($request->validated('campus_id'));

        try {
            $inviter->handle($request->user(), $request->validated('email'), RoleEcole::GestionnaireDePage, $site->institution, $site, mandat: $request->attributes->get('mandat'));
        } catch (InvitationImpossible $refus) {
            return back()->withInput()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('ecole.invitations.index', $request->query->has('mandat') ? ['mandat' => $request->query('mandat')] : [])->with('status', 'Invitation créée : le courrier part à l’adresse indiquée.');
    }

    public function annuler(AnnulerInvitationRequest $request, string $invitation, AnnulerInvitation $annuler): RedirectResponse
    {
        $invitation = $this->invitationDuPerimetre($request, 'cancel', $invitation);

        try {
            $annuler->handle($invitation, $request->validated('motif'), $request->user());
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('ecole.invitations.index', $request->query->has('mandat') ? ['mandat' => $request->query('mandat')] : [])->with('status', 'Invitation annulée.');
    }

    public function renvoyer(RenvoyerInvitationRequest $request, string $invitation, RenvoyerInvitation $renvoyer): RedirectResponse
    {
        $invitation = $this->invitationDuPerimetre($request, 'resend', $invitation);

        try {
            $renvoyer->handle($invitation, $request->user());
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('ecole.invitations.index', $request->query->has('mandat') ? ['mandat' => $request->query('mandat')] : [])->with('status', 'Courrier renvoyé.');
    }

    /**
     * Une invitation inconnue et une invitation d'une autre école reçoivent la même réponse : introuvable.
     */
    private function invitationDuPerimetre(Request $request, string $geste, string $identifiant): SchoolInvitation
    {
        $invitation = SchoolInvitation::query()->managedBy($request->user(), $request->attributes->get('mandat'))->find($identifiant);

        abort_if($invitation === null || Gate::forUser($request->user())->denies($geste, $invitation), 404);

        return $invitation;
    }
}
