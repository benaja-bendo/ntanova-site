<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\RenvoyerDepuisLEcole;
use App\Actions\Mandats\InviterSelonModele;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invitations\AnnulerInvitationRequest;
use App\Http\Requests\Invitations\InviterParDirecteurRequest;
use App\Http\Requests\Invitations\RenvoyerInvitationRequest;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Support\AccesEnPhrases;
use App\Support\AdressesEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class InvitationController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $directeur = $request->user();
        /** @var SchoolMembership $mandat */
        $mandat = $request->attributes->get('mandat');
        if ($request->route('numero') === null && AdressesEcole::siteReference($mandat) !== null) {
            return redirect()->to(AdressesEcole::invitations($mandat));
        }

        $sites = Campus::query()->directedBy($directeur, $mandat)->with('institution')->get()->sortBy(fn (Campus $site) => $site->displayName())->values();
        $invitations = SchoolInvitation::query()->managedBy($directeur, $mandat)->with(['institution', 'campus', 'fonction', 'membership'])->latest()->orderByDesc('id')->limit(100)->get();

        return view('ecole.invitations', [
            'mandat' => $mandat,
            'sites' => $sites,
            'invitations' => $invitations,
            // Une invitation expirée ne se renvoie que si aucune plus récente ne la remplace.
            'renvoyables' => $invitations->unique(fn (SchoolInvitation $i) => implode('|', [$i->email, $i->campus_id, $i->role->value, $i->school_function_id]))
                ->filter(fn (SchoolInvitation $i) => in_array($i->effectiveStatus(), [StatutInvitation::EnAttente, StatutInvitation::Expiree], true))->pluck('id'),
            'composes' => SchoolFunction::query()->modifiables($mandat)->with('campus')->orderBy('name')->orderBy('id')->get()
                ->reject(fn (SchoolFunction $f) => $f->estLeModele() || AccesEnPhrases::gestes($f->permissions) === [])->values(),
        ]);
    }

    public function store(InviterParDirecteurRequest $request, InviterSelonModele $inviter): RedirectResponse
    {
        /** @var SchoolMembership $mandat */
        $mandat = $request->attributes->get('mandat');
        try {
            $invitation = $inviter->handle($request->user(), $mandat, $request->validated());
        } catch (InvitationImpossible $refus) {
            return back()->withInput()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->to($this->retour($request, $mandat))->with('status', 'Invitation envoyée à '.$invitation->email.'. Elle apparaît plus bas.');
    }

    public function annuler(AnnulerInvitationRequest $request, AnnulerInvitation $annuler): RedirectResponse
    {
        /** @var SchoolMembership $mandat */
        $mandat = $request->attributes->get('mandat');
        $invitation = $this->invitationDuPerimetre($request, 'cancel', (string) $request->route('invitation'));

        try {
            $annuler->handle($invitation, $request->validated('motif'), $request->user());
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->to($this->retour($request, $mandat))->with('status', 'Invitation annulée.');
    }

    public function renvoyer(RenvoyerInvitationRequest $request, RenvoyerDepuisLEcole $renvoyer): RedirectResponse
    {
        /** @var SchoolMembership $mandat */
        $mandat = $request->attributes->get('mandat');
        $invitation = $this->invitationDuPerimetre($request, 'resend', (string) $request->route('invitation'));

        try {
            $renvoyer->handle($invitation, $request->user(), $mandat);
        } catch (InvitationImpossible $refus) {
            return back()->withErrors(['invitation' => $refus->getMessage()]);
        }

        return redirect()->to($this->retour($request, $mandat))->with('status', 'Invitation renvoyée à '.$invitation->email.'.');
    }

    private function retour(Request $request, SchoolMembership $mandat): string
    {
        if (AdressesEcole::siteReference($mandat) !== null) {
            return AdressesEcole::invitations($mandat);
        }

        return route('ecole.invitations.index', $request->query->has('mandat') ? ['mandat' => $request->query('mandat')] : []);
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
