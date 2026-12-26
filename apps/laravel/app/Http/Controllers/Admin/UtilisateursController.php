<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\AccesDUnePersonne;
use App\Actions\Acces\ChercherPersonnes;
use App\Actions\Acces\ConsequencesCompte;
use App\Http\Controllers\Controller;
use App\Models\SchoolEnquiry;
use App\Models\User;
use App\Support\Acces\RechercheGardee;
use App\Support\Acces\Relecture;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class UtilisateursController extends Controller
{
    private RechercheGardee $recherches;

    public function __construct()
    {
        $this->recherches = new RechercheGardee('personnes');
    }

    public function chercher(Request $request): RedirectResponse
    {
        $champs = $request->validate(['recherche' => 'nullable|string|max:120', 'role' => 'nullable|string|max:20']);

        return to_route('admin.utilisateurs.index', array_filter([
            'role' => $this->filtre($champs['role'] ?? null), 'liste' => $this->recherches->garder($request, $champs['recherche'] ?? null),
        ]));
    }

    public function index(Request $request, ChercherPersonnes $chercher): View
    {
        $filtre = $this->filtre($request->query('role'));
        $recherche = $this->recherches->lire($request, $request->query('liste'));
        $liste = $recherche === '' ? null : $request->query('liste');

        return view('admin.utilisateurs', [
            'personnes' => $chercher->handle($recherche, $filtre)->appends(array_filter(['role' => $filtre, 'liste' => $liste])),
            'recherche' => $recherche, 'filtre' => $filtre, 'liste' => $liste, 'perdue' => $request->has('liste') && $liste === null,
            'signalements' => $filtre !== 'abus' ? collect() : SchoolEnquiry::query()->whereNotNull('abuse_reported_at')->with('auteur:id,name')
                ->orderByDesc('abuse_reported_at')->limit(10)->get(['id', 'user_id', 'destination', 'abuse_reported_at', 'abuse_reason']),
        ]);
    }

    public function voir(Request $request, string $compte, AccesDUnePersonne $acces): View
    {
        return view('admin.personne', $acces->handle(User::query()->findOrFail($compte)) + [
            'liste' => $this->recherches->lire($request, $request->query('liste')) === '' ? null : $request->query('liste'),
        ]);
    }

    public function basculerDialogue(Request $request, string $compte, ConsequencesCompte $consequences): RedirectResponse
    {
        $cible = User::query()->findOrFail($compte);
        if ($cible->is($request->user())) {
            return back()->withErrors(['compte' => 'C’est ton propre compte : un autre membre de l’équipe doit le faire. Rien n’a changé.']);
        }
        $champs = $request->validate([
            'geste' => 'required|in:bloquer,retablir',
            'motif' => 'required_if:geste,bloquer|nullable|string|min:3|max:240',
        ], ['motif.required_if' => 'Écris le motif : il reste entre nous.'], ['motif' => '« Motif de la suspension »']);
        $suspendre = $champs['geste'] === 'bloquer';
        abort_if($cible->estBloqueDialogue() === $suspendre, 409);
        $agir = fn () => $this->messagerie($request->user(), $cible->id, $suspendre, $champs['motif'] ?? null);
        if ($page = Relecture::demander($request, $agir, fn () => $consequences->messagerie($cible, $suspendre))) {
            return $page;
        }
        $agir();

        return back()->with('status', $suspendre ? 'Envoi de messages suspendu pour '.$cible->name.'.' : 'Envoi de messages rétabli pour '.$cible->name.'.');
    }

    private function messagerie(User $auteur, string $id, bool $suspendre, ?string $motif): void
    {
        DB::transaction(function () use ($auteur, $id, $suspendre, $motif): void {
            $cible = User::query()->lockForUpdate()->findOrFail($id);
            abort_if($cible->estBloqueDialogue() === $suspendre, 409);
            $cible->forceFill([
                'dialogue_blocked_at' => $suspendre ? now() : null,
                'dialogue_blocked_reason' => $suspendre ? trim((string) $motif) : null,
                'dialogue_blocked_by' => $suspendre ? $auteur->id : null,
            ])->save();
            $trace = activity('dialogue')->causedBy($auteur)->performedOn($cible)->event($suspendre ? 'dialogue_bloque' : 'dialogue_retabli');
            if ($suspendre) {
                $trace->withProperties(['motif' => $cible->dialogue_blocked_reason]);
            }
            $trace->log($suspendre ? 'Messagerie visiteur suspendue' : 'Messagerie visiteur rétablie');
        });
    }

    private function filtre(mixed $valeur): ?string
    {
        return is_string($valeur) && isset(ChercherPersonnes::FILTRES[$valeur]) ? $valeur : null;
    }
}
