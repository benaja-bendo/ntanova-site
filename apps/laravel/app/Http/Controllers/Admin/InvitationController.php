<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\ConsequencesInvitation;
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
use App\Support\Acces\RechercheGardee;
use App\Support\Acces\Relecture;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvitationController extends Controller
{
    private RechercheGardee $recherches;

    public function __construct(private ConsequencesInvitation $consequences)
    {
        $this->recherches = new RechercheGardee('invitations');
    }

    public function chercher(Request $request): RedirectResponse
    {
        $champs = $request->validate(['recherche_inv' => 'nullable|string|max:120', 'recherche_ecole' => 'nullable|string|max:120', 'statut_inv' => 'nullable|string|max:20']);

        return redirect()->to(route('admin.invitations.index', array_filter([
            'recherche_ecole' => $champs['recherche_ecole'] ?? null, 'statut_inv' => $champs['statut_inv'] ?? null,
            'liste' => $this->recherches->garder($request, $champs['recherche_inv'] ?? null),
        ])).'#liste-invitations');
    }

    public function index(Request $request): View
    {
        $champs = $request->validate([
            'recherche_ecole' => 'nullable|string|max:120',
            'statut_inv' => ['nullable', Rule::in(array_map(fn (StatutInvitation $s): string => $s->value, StatutInvitation::cases()))],
            'institution_id' => 'nullable|uuid',
        ]);

        $rechercheEcole = trim((string) ($champs['recherche_ecole'] ?? ''));
        $rechercheInv = $this->recherches->lire($request, $request->query('liste'));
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
            ->with(['institution.campuses', 'campus'])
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
            'liste' => $rechercheInv === '' ? null : $request->query('liste'),
            'statutInv' => $statutInv,
            'roles' => [RoleEcole::Directeur, RoleEcole::GestionnaireDePage],
            'canaux' => CanalVerification::cases(),
        ]);
    }

    public function store(InviterParAdministrationRequest $request, InviterDansUneEcole $inviter): RedirectResponse
    {
        $donnees = $request->validated();
        $role = RoleEcole::from($donnees['role']);
        $ecole = Institution::query()->findOrFail($donnees['institution_id']);
        $site = isset($donnees['campus_id']) ? Campus::query()->findOrFail($donnees['campus_id']) : null;
        $agir = fn (bool $essai) => $this->ouRefus(fn () => $inviter->handle($request->user(), $donnees['email'], $role, $ecole, $site,
            CanalVerification::from($donnees['verification_channel']), $donnees['verified_on'], $donnees['verification_note'], administration: true, essai: $essai));
        if ($page = Relecture::demander($request, fn () => $agir(true), fn () => $this->consequences->inviter($donnees['email'], $role, $ecole, $site))) {
            return $page;
        }
        $agir(false);

        return redirect()->route('admin.invitations.index')->with('status', 'Invitation créée : le courrier part à l’adresse indiquée.');
    }

    public function annuler(AnnulerInvitationRequest $request, SchoolInvitation $invitation, AnnulerInvitation $annuler): RedirectResponse
    {
        $agir = fn () => $this->ouRefus(fn () => $annuler->handle(clone $invitation, $request->validated('motif'), $request->user()));
        if ($page = Relecture::demander($request, $agir, fn () => $this->consequences->annuler($invitation))) {
            return $page;
        }
        [$garde, $expiree] = [$invitation->directionSurLeDepart(), $invitation->isExpired()];
        $agir();

        // Le geste existe aussi sur la page d'une direction : on revient d'où l'on vient.
        return redirect()->to($request->input('retour') === 'direction' ? route('admin.gouvernance.voir', $invitation->institution_id) : route('admin.invitations.index'))
            ->with('status', ($expiree ? 'Départ annulé.' : 'Invitation annulée.').($garde ? ' '.$garde->user->name.' garde la direction.' : ''));
    }

    /** Un refus revient sur la page, avec ce qui a été écrit. */
    private function ouRefus(Closure $geste): void
    {
        try {
            $geste();
        } catch (InvitationImpossible $refus) {
            throw ValidationException::withMessages(['invitation' => $refus->getMessage()]);
        }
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
