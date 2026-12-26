<?php

namespace App\Http\Controllers;

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\RefuserInvitation;
use App\Exceptions\InvitationImpossible;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class InvitationRecueController extends Controller
{
    public function accepter(Request $request, string $invitation, AccepterInvitation $accepter): RedirectResponse
    {
        try {
            $mandat = $accepter->handle($invitation, $request->user());
        } catch (InvitationImpossible $refus) {
            return $this->refus($refus);
        } catch (MandatImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        if ($mandat->starts_at?->isFuture() && ! $mandat->revoked_at) {
            return redirect()->route('mon-compte')->with('status', 'Invitation acceptée. Votre accès commencera à la date prévue.');
        }
        $actif = SchoolMembership::query()->disponibles($request->user())->whereKey($mandat->id)->exists();

        return $actif
            ? redirect()->to(AdressesEcole::bienvenue($mandat))
            : redirect()->route('mon-compte')->with('status', 'Cette invitation a déjà été acceptée. Cet accès est inactif.');
    }

    public function refuser(Request $request, string $invitation, RefuserInvitation $refuser): RedirectResponse
    {
        try {
            $refuser->handle($invitation, $request->user());
        } catch (InvitationImpossible $refus) {
            return $this->refus($refus);
        }

        return redirect()->route('mon-compte')->with('status', 'Invitation refusée.');
    }

    /**
     * Une invitation inconnue ou adressée à quelqu'un d'autre répond partout pareil : 404.
     */
    private function refus(InvitationImpossible $refus): RedirectResponse
    {
        abort_if($refus->estIntrouvable(), 404);

        return back()->withErrors(['invitation' => $refus->getMessage()]);
    }
}
