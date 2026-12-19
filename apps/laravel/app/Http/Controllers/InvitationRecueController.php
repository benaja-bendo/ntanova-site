<?php

namespace App\Http\Controllers;

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\RefuserInvitation;
use App\Exceptions\InvitationImpossible;
use App\Exceptions\MandatImpossible;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class InvitationRecueController extends Controller
{
    public function accepter(Request $request, string $invitation, AccepterInvitation $accepter): RedirectResponse
    {
        try {
            $accepter->handle($invitation, $request->user());
        } catch (InvitationImpossible $refus) {
            return $this->refus($refus);
        } catch (MandatImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->route('mon-compte')->with('status', 'Invitation acceptée : votre accès à l’école est ouvert.');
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
