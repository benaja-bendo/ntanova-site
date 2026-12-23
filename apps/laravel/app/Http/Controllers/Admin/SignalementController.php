<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\LireReleve;
use App\Actions\Ecoles\RapprocherReleve;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Recherche\TexteRecherche;
use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Http\Requests\DecisionSignalementRequest;
use App\Http\Requests\NouveauSignalementRequest;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\SchoolReport;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SignalementController extends Controller
{
    /** Ces mots sont dans presque tous les noms : seuls, ils rapprocheraient des écoles sans rapport. */
    private const MOTS_COURANTS = ['ecole', 'ecoles', 'groupe', 'complexe', 'scolaire', 'college', 'lycee', 'institut', 'centre', 'maternelle', 'primaire',
        'prive', 'privee', 'public', 'publique', 'les', 'des'];

    public function index(): View
    {
        return view('admin.signalements', [
            'envoi' => Str::uuid(),
            'signalements' => SchoolReport::query()->whereIn('status', ['soumis', 'examen', 'precision'])->oldest()->orderBy('id')->paginate(15),
        ]);
    }

    public function creer(NouveauSignalementRequest $request, RecevoirSignalement $action): RedirectResponse
    {
        $item = $action->formulaire($request->user(), $request->validated(), true);

        return redirect()->route('admin.signalements.examiner', $item);
    }

    public function examiner(Request $request, string $id, LireReleve $lire, RapprocherReleve $rapprocher, VerifierRepresentationSite $representation): View
    {
        $item = SchoolReport::query()->findOrFail($id);
        abort_if($item->author_id === $request->user()->id && $item->origin !== 'administration', 403);
        $choix = $request->validate(['nom' => 'nullable|string|max:200', 'site' => 'nullable|uuid', 'ecole' => 'nullable|uuid', 'creer' => 'nullable|boolean']);
        $releve = $item->origin === 'relais' ? $lire->handle($item) : null;
        if ($releve) {
            $item->load('photos');
            if ($request->user()->roles()->whereIn('name', ['administrateur', 'fondateur'])->where('guard_name', 'web')->exists()) {
                $item->load('contacts');
            }
        }

        // Le relais a pu reconnaître l'école : l'écran s'ouvre alors sur elle, et l'agent garde le choix.
        $choisi = isset($choix['site']) || isset($choix['ecole']) || ($choix['creer'] ?? false);
        $siteId = $choisi ? $choix['site'] ?? null : $releve['site_id'] ?? null;
        $site = $siteId ? Campus::query()->whereHas('institution')->with('institution')->find($siteId) : null;
        $ecoleId = $choisi ? $choix['ecole'] ?? null : $releve['ecole_id'] ?? null;
        $ecole = $ecoleId && ! $site ? $this->ecoles()->find($ecoleId) : null;
        abort_if($choisi && ! ($choix['creer'] ?? false) && ! $site && ! $ecole, 404);

        $recherche = $choix['nom'] ?? $item->school_name;

        return view('admin.signalement', [
            'item' => $item,
            'releve' => $releve,
            'site' => $site,
            'ecole' => $ecole,
            'rapprochement' => $releve && $site ? $rapprocher->handle($releve, $site) : null,
            'ecoleConfirme' => $site !== null && $representation->ecoleConfirme($site),
            'proche' => $releve && $releve['position'] ? $lire->plusProche($releve['position'], $item->campus_id) : null,
            'recherche' => $recherche,
            'ecoles' => $this->chercher((string) $recherche)->paginate(15)->withQueryString(),
        ]);
    }

    public function decider(DecisionSignalementRequest $request, string $id, ExaminerSignalement $action): RedirectResponse
    {
        $item = $action->handle($request->user(), $id, $request->validated(), true);
        $suite = match (true) {
            $item->status !== 'rattache' => null,
            $item->campus?->publication === Publication::Brouillon => ['Ouvrir le brouillon de cette école', route('admin.catalogue.publier.voir', $item->campus)],
            CampusSectionProposal::query()->where('campus_id', $item->campus_id)->where('status', 'a_confirmer')->exists() => ['Voir les changements envoyés à l’école', route('admin.rubriques.index', ['recherche' => $item->campus?->public_number, 'statut' => 'ecole'])],
            CampusSectionProposal::query()->where('campus_id', $item->campus_id)->whereIn('status', CampusSectionProposal::EN_COURS)->exists() => ['Relire les changements proposés', route('admin.rubriques.index', ['recherche' => $item->campus?->public_number])],
            default => null,
        };
        $fait = match ($request->validated('geste')) {
            'creer' => 'École créée en brouillon : rien ne paraît encore.',
            'ajouter' => 'Site ajouté en brouillon : rien ne paraît encore.',
            'rattacher' => 'Relevé rattaché à cette école.',
            default => 'Réponse enregistrée.',
        };

        return redirect()->route('admin.signalements.index')
            ->with('status', $fait.($item->status === 'rattache' && $item->origin !== 'relais' ? ' Personne n’a reçu d’accès à cette école.' : ''))->with('suite', $suite);
    }

    /** @return Builder<Institution> */
    private function ecoles(): Builder
    {
        return Institution::query()->with(['campuses' => fn ($q) => $q->orderBy('label')])->withCount([
            'memberships as mandats_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
            'titres as promoteurs_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
        ]);
    }

    /** @return Builder<Institution> */
    private function chercher(string $nom): Builder
    {
        $normalise = TexteRecherche::normaliser($nom);
        $tous = collect(explode(' ', $normalise))->filter(fn (string $mot): bool => mb_strlen($mot) > 2);
        $propres = $tous->diff(self::MOTS_COURANTS);
        $mots = ($propres->isEmpty() ? $tous : $propres)->take(6);

        return $this->ecoles()->where(function (Builder $query) use ($mots, $normalise): void {
            $colonne = TexteRecherche::sql('name');
            foreach ($mots->isEmpty() ? [$normalise] : $mots as $mot) {
                if ($mot !== '') {
                    $query->orWhereRaw("strpos($colonne, ?) > 0", [$mot]);
                }
            }
        })->orderBy('name')->orderBy('id');
    }
}
