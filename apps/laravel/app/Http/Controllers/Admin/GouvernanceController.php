<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\ConsequencesDirection;
use App\Actions\Ecoles\EtatPriveDuSite;
use App\Actions\Gouvernance\NommerDirection;
use App\Actions\Gouvernance\TableauGouvernance;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Gouvernance\TraiterPropriete;
use App\Enums\RoleEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\NominationRequest;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Support\Acces\Relecture;
use App\Support\DatesScolaires;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GouvernanceController extends Controller
{
    public function __construct(private ConsequencesDirection $consequences) {}

    public function index(Request $request): View
    {
        $nom = $request->validate(['nom' => 'nullable|string|max:200'])['nom'] ?? null;
        $ecoles = Institution::query()->when($nom, fn ($q) => $q->whereRaw('strpos(lower(name), lower(?)) > 0', [$nom]))
            ->withExists(['memberships as vacance' => fn ($q) => $q->vacances()])
            ->addSelect(['desaccord' => GovernanceCase::query()->selectRaw('count(*)')->whereColumn('institution_id', 'institutions.id')->whereNull('closed_at')])
            ->with(['campuses', 'memberships' => fn ($q) => $q->enCours()->where('role', RoleEcole::Directeur)->with(['user:id,name', 'campus'])->orderBy('id')])
            ->orderByDesc('desaccord')->orderByDesc('vacance')->orderBy('name')->orderBy('id')->paginate(15)->withQueryString();

        return view('admin.gouvernances', compact('ecoles', 'nom'));
    }

    public function voir(Request $request, Institution $ecole, TableauGouvernance $tableau): View
    {
        $visee = Place::visee($request, 'gouvernance');
        $donnees = $tableau->handle($ecole);

        $acces = SchoolMembership::query()->nonEchus()->where('institution_id', $ecole->id)->with(['user:id,name,email', 'campus', 'fonction'])->orderByRaw("role = 'directeur' desc")->orderBy('id')->paginate(20, pageName: 'equipe');

        $peutRanger = $request->user()->peutEnInterne('decider') && $request->user()->peutEnInterne('publier');

        return view('admin.gouvernance', ['visee' => $visee, 'peutRanger' => $peutRanger, 'acces' => $acces, 'dossiers' => $donnees['dossiers']->sortBy(fn (GovernanceCase $cas): bool => $cas->id !== $visee)] + $donnees);
    }

    public function verifier(Request $request, Institution $ecole, TraiterPropriete $action): RedirectResponse
    {
        $champs = $request->validate(['email' => 'required|email|max:254', 'site' => 'nullable|uuid', 'canal' => 'required|in:appel,sur_place,ecrit',
            'date' => 'required|date_format:Y-m-d|before_or_equal:'.DatesScolaires::aujourdhui(), 'note' => 'required|string|min:3|max:300', 'confirmation' => 'accepted'],
            ['date.before_or_equal' => DatesScolaires::FUTUR],
            ['email' => '« Adresse e-mail de la personne »', 'site' => '« L’école entière, ou un seul lieu ? »', 'canal' => '« Comment as-tu vérifié ? »', 'date' => '« Jour de la vérification »', 'note' => '« Qui a confirmé, et comment »',
                'confirmation' => 'J’ai vérifié cette responsabilité sans passer par la personne concernée.']);
        $agir = fn () => $action->verifier($request->user(), $ecole->id, $champs);
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->verifier($ecole, $champs))) {
            return $page;
        }
        $agir();

        return back()->with('status', 'Promoteur enregistré. La personne doit encore confirmer depuis « Mon compte ».');
    }

    public function terminer(Request $request, Institution $ecole, string $titre, TraiterPropriete $action): RedirectResponse
    {
        $motif = $this->motif($request);
        $agir = fn () => $action->terminer($request->user(), $ecole->id, $titre, $motif);
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->terminer($ecole, SchoolOwnership::query()->with(['user', 'campus'])->findOrFail($titre)))) {
            return $page;
        }
        $agir();

        return back()->with('status', 'Cette personne n’est plus promoteur ici. Ses autres accès n’ont pas changé.');
    }

    public function nommer(NominationRequest $request, Institution $ecole, NommerDirection $action): RedirectResponse
    {
        $champs = $request->validated();
        $agir = fn (bool $essai) => $action->handle($request->user(), $ecole, $champs, essai: $essai);
        if ($page = Relecture::demander($request, fn () => $agir(true), fn () => $this->consequences->nommer($ecole, $champs))) {
            return $page;
        }
        $agir(false);

        return back()->with('status', 'Invitation envoyée. La personne doit encore l’accepter.');
    }

    public function ouvrir(Request $request, Institution $ecole, TraiterLitige $action): RedirectResponse
    {
        $champs = $request->validate(['site' => 'nullable|uuid']);
        $motif = $this->motif($request, 'Qui n’est pas d’accord, et sur quoi');
        $agir = fn () => $action->ouvrir($request->user(), $ecole->id, $champs['site'] ?? null, $motif);
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->ouvrir($ecole, $champs['site'] ?? null))) {
            return $page;
        }
        $agir();

        return back()->with('status', 'Désaccord ouvert. Personne ne peut être nommé ici tant qu’il n’est pas clos.');
    }

    public function clore(Request $request, Institution $ecole, string $cas, TraiterLitige $action): RedirectResponse
    {
        $motif = $this->motif($request, 'Ce que tu as vérifié, et ta conclusion');
        $agir = fn () => $action->clore($request->user(), $ecole->id, $cas, $motif);
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->clore($ecole, GovernanceCase::query()->with('campus')->findOrFail($cas)))) {
            return $page;
        }
        $agir();

        return back()->with('status', 'Désaccord clos. Personne n’a été nommé.');
    }

    public function espace(Request $request, Institution $ecole, string $site, EtatPriveDuSite $action): RedirectResponse
    {
        $champs = $request->validate(['initial' => 'required|in:a_verifier,ouvert,suspendu', 'statut' => 'required|in:ouvert,suspendu']);
        $motif = $this->motif($request);
        $agir = fn () => $action->handle($request->user(), $ecole->id, $site, $champs['initial'], $champs['statut'], $motif);
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->espace($ecole, $site, $champs['statut']))) {
            return $page;
        }
        $agir();

        return back()->with('status', $champs['statut'] === 'ouvert' ? 'Espace privé ouvert. La page publique n’a pas changé.' : 'Espace privé suspendu. La page publique n’a pas changé.');
    }

    /** @param string $libelle le nom du champ, tel qu'il se lit à l'écran */
    private function motif(Request $request, string $libelle = 'Motif'): string
    {
        return $request->validate(['motif' => 'required|string|min:3|max:500'], attributes: ['motif' => '« '.$libelle.' »'])['motif'];
    }
}
