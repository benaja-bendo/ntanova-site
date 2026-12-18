<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Acces\RepondreAInvitation;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvitationRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Identite;
use App\Metier\Acces\InvitationsRecues;
use App\Metier\Acces\ReponseAInvitation;
use App\Metier\Acces\SessionFermee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Les invitations nominatives reçues, depuis « Mon compte ». Lire ne change rien ; chaque décision est un POST. */
final class InvitationController extends Controller
{
    public function index(Request $r, Identite $personne, InvitationsRecues $invitations): View|RedirectResponse
    {
        try {
            $liste = $invitations->enAttente($personne);
        } catch (SessionFermee) {
            return $this->fermer($r);
        }

        return view('compte.invitations', ['invitations' => $liste]);
    }

    public function store(InvitationRequest $r, Identite $personne, RepondreAInvitation $repondre): RedirectResponse
    {
        $reponse = $repondre->handle($personne, $r->string('invitation')->value(), $r->accepte());

        return match ($reponse) {
            ReponseAInvitation::Acceptee => redirect()->route('compte.acces')->with('statut', $reponse->libelle()),
            ReponseAInvitation::Refusee => redirect()->route('invitations')->with('statut', $reponse->libelle()),
            ReponseAInvitation::SessionFermee => $this->fermer($r),
            default => redirect()->route('invitations')->withErrors(['invitation' => $reponse->libelle()]),
        };
    }

    private function fermer(Request $r): RedirectResponse
    {
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', ReponseAInvitation::SessionFermee->libelle());
    }
}
