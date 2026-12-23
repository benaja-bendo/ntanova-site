<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Mandats\DeleguerFonction;
use App\Actions\Mandats\GererEquipe;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleguerFonctionRequest;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class EquipeController extends Controller
{
    public function __construct(private ResoudreMandatSite $resolution) {}

    public function index(Request $request): View|RedirectResponse
    {
        $direction = $this->direction($request);
        if ($request->route('numero') === null && AdressesEcole::siteReference($direction) !== null) {
            return redirect()->to(AdressesEcole::equipe($direction));
        }

        $sites = Campus::query()->ouvert()->where('institution_id', $direction->institution_id)
            ->when($direction->campus_id, fn ($q) => $q->whereKey($direction->campus_id))->orderBy('label')->get();
        $fonctions = SchoolFunction::query()->where('institution_id', $direction->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereIn('campus_id', $sites->modelKeys()))->with('campus')->orderBy('name')->get();
        $equipe = SchoolMembership::query()->equipe($direction)->with(['user:id,name', 'campus:'.Campus::COLONNES_DU_NOM, 'fonction'])
            ->orderByRaw('revoked_at is not null')->orderByDesc('status_changed_at')->orderBy('id')->paginate(15);
        $invitations = SchoolInvitation::query()->managedBy($request->user(), $direction)->encoreOffertes()
            ->where('role', RoleEcole::Personnel)->with(['fonction', 'campus:'.Campus::COLONNES_DU_NOM, 'institution:id,name'])->latest()->get();

        return view('ecole.equipe', compact('direction', 'sites', 'fonctions', 'equipe', 'invitations'));
    }

    public function inviter(DeleguerFonctionRequest $request, DeleguerFonction $action): RedirectResponse
    {
        $direction = $this->direction($request);
        $action->handle($request->user(), $direction->id, $request->validated());

        return redirect()->to(AdressesEcole::equipe($direction))->with('status', 'Invitation enregistrée. La personne devra l’accepter pour entrer.');
    }

    public function modifier(Request $request, GererEquipe $action): RedirectResponse
    {
        $membre = (string) $request->route('membre');
        $direction = $this->direction($request);
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'geste' => 'required|in:suspendre,retablir,retirer', 'motif' => 'required|string|min:3|max:500']);
        $action->handle($request->user(), $direction->id, $membre, $champs['geste'], (int) $champs['revision'], $champs['motif']);

        return back()->with('status', 'Attribution mise à jour.');
    }

    public function questions(Request $request): RedirectResponse
    {
        $membre = (string) $request->route('membre');
        $direction = $this->direction($request);
        $personne = SchoolMembership::query()->equipe($direction)
            ->whereIn('role', [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage])
            ->whereNull('revoked_at')->findOrFail($membre);
        $autoriser = (bool) $request->boolean('autoriser');
        $personne->forceFill(['can_answer_enquiries' => $autoriser])->save();

        activity('equipe')->causedBy($request->user())->performedOn($personne)->event('delegation_questions')
            ->withProperties(['can_answer_enquiries' => $autoriser])->log($autoriser ? 'Délégation des questions visiteurs accordée' : 'Délégation des questions visiteurs retirée');

        return back()->with('status', $autoriser
            ? 'Ce membre peut désormais lire et répondre aux questions des visiteurs.'
            : 'La délégation de réponse aux questions a été retirée.');
    }

    public function historique(Request $request): View|RedirectResponse
    {
        $membre = (string) $request->route('membre');
        $direction = $this->direction($request);
        $personne = SchoolMembership::query()->equipe($direction)->with(['user:id,name', 'campus:'.Campus::COLONNES_DU_NOM, 'fonction'])->findOrFail($membre);
        if ($request->route('numero') === null && AdressesEcole::siteReference($direction) !== null) {
            return redirect()->to(AdressesEcole::equipeHistorique($direction, $personne));
        }

        $journal = Activity::query()->whereIn('log_name', ['mandats', 'equipe'])->where('subject_type', $personne->getMorphClass())
            ->where('subject_id', $personne->id)->latest('id')->paginate(30);

        return view('ecole.historique', compact('direction', 'personne', 'journal'));
    }

    private function direction(Request $request): SchoolMembership
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [, $direction] = $this->resolution->pourDirection(
                $request->user(),
                $numero,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
                false,
            );

            return $direction;
        }

        return SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)
            ->with('campus', 'institution')->findOrFail((string) $request->route('mandat'));
    }
}
