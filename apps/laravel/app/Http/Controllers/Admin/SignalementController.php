<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\AlertesReleve;
use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\LireReleve;
use App\Actions\Ecoles\RapprocherReleve;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Ecoles\ReconnaitreEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pilotage\MesuresDePilotage;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Relais\GainDuReleve;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Http\Requests\DecisionSignalementRequest;
use App\Http\Requests\NouveauSignalementRequest;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SignalementController extends Controller
{
    private const PAR_PAGE = 15;

    public function index(Request $request, AlertesReleve $alertes): View
    {
        if ($request->query('liste') === 'acceptes') {
            return view('admin.releves-acceptes', ['releves' => MesuresDePilotage::acceptes(MesuresDePilotage::debut())
                ->select(['school_reports.id', 'school_name', 'campus_id', 'geste', 'accepte_le'])->with('campus.institution')
                ->orderByDesc('accepte_le')->orderBy('school_reports.id')->paginate(self::PAR_PAGE)->withQueryString()]);
        }

        // Ce qui attend une réponse du relais passe après ce qui attend NTanova.
        $signalements = SchoolReport::query()->whereIn('status', ['soumis', 'examen', 'precision'])->with('photos')
            ->orderByRaw("status = 'precision'")->oldest()->orderBy('id')->paginate(self::PAR_PAGE);

        return view('admin.signalements', [
            'envoi' => Str::uuid(),
            'signalements' => $signalements,
            'lus' => $alertes->pour($signalements->getCollection()->toBase()),
        ]);
    }

    public function creer(NouveauSignalementRequest $request, RecevoirSignalement $action): RedirectResponse
    {
        $item = $action->formulaire($request->user(), $request->validated(), true);

        return redirect()->route('admin.signalements.examiner', $item);
    }

    public function examiner(Request $request, string $id, LireReleve $lire, RapprocherReleve $rapprocher, VerifierRepresentationSite $representation, ReconnaitreEcole $reconnaitre, ProposerRubrique $proposer, GainDuReleve $gain): View
    {
        $item = SchoolReport::query()->findOrFail($id);
        abort_if($item->author_id === $request->user()->id && $item->origin !== 'administration', 403);
        $choix = $request->validate(['nom' => 'nullable|string|max:200', 'site' => 'nullable|uuid', 'ecole' => 'nullable|uuid', 'creer' => 'nullable|boolean']);
        $releve = $item->origin === 'relais' ? $lire->handle($item) : null;
        if ($releve) {
            $item->load('photos');
            if ($request->user()->voitContactsPrives()) {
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
        $ouvert = in_array($item->status, ['soumis', 'precision', 'examen'], true);
        $position = array_filter([$request->old('latitude') ?? $releve['position']['latitude'] ?? null, $request->old('longitude') ?? $releve['position']['longitude'] ?? null], is_numeric(...));
        $proches = $ouvert && ! $site ? $reconnaitre->handle([
            'nom' => (string) $request->old('nom', $item->school_name), 'ville' => $request->old('ville', $item->city),
            'quartier' => $request->old('quartier', $item->district), 'libelle' => $request->old('libelle'),
            'position' => count($position) === 2 ? ['latitude' => (float) $position[0], 'longitude' => (float) $position[1]] : null,
            'numeros' => $releve ? ReconnaitreEcole::numeros($item) : [], 'ecole' => $ecole,
        ]) : [];

        return view('admin.signalement', [
            'item' => $item,
            'releve' => $releve,
            'site' => $site,
            'ecole' => $ecole,
            'rapprochement' => $releve && $site ? $rapprocher->handle($releve, $site) : null,
            'photosPage' => $releve && $site ? $proposer->photosPourPageSansPhoto($item, $site) : null,
            'gain' => $releve && $ouvert ? $gain->evaluer($item, $releve, $site, $request->user()) : null,
            'ecoleConfirme' => $site !== null && $representation->ecoleConfirme($site),
            'proche' => $proche = $releve ? $lire->ecoleProche($item, $releve) : null,
            'alertes' => $releve ? AlertesReleve::phrases($item, $releve, $proche) : [],
            'file' => Place::portee($request) ? null : $this->place($item, $request->user()),
            'proches' => $proches,
            'chercheNom' => isset($choix['nom']),
            'recherche' => $recherche,
            'ecoles' => $this->chercher((string) $recherche)->paginate(15)->withQueryString(),
        ]);
    }

    public function decider(DecisionSignalementRequest $request, string $id, ExaminerSignalement $action, GainDuReleve $gain): RedirectResponse
    {
        if ($choix = ReconnaitreEcole::choix($request->validated('reponse'))) {
            $suite = ['id' => $id] + ($choix['geste'] === 'meme' ? ['site' => $choix['site']->id] : ['ecole' => $choix['site']->institution_id]);

            return redirect()->to(route('admin.signalements.examiner', $suite).'#decision')
                ->withInput($choix['geste'] === 'meme' ? [] : ['geste' => 'ajouter'] + $request->except(['reponse', 'raison', 'vues', 'compare', 'portee', 'nom', '_token']));
        }
        $item = $action->handle($request->user(), $id, $request->validated(), true);
        $suite = match (true) {
            $item->status !== 'rattache' => null,
            $item->campus?->publication === Publication::Brouillon => ['Ouvrir le brouillon de cette école', route('admin.catalogue.publier.voir', $item->campus)],
            CampusSectionProposal::query()->where('campus_id', $item->campus_id)->where('status', 'a_confirmer')->exists() => ['Voir les changements envoyés à l’école', route('admin.rubriques.index', ['recherche' => $item->campus?->public_number, 'statut' => 'ecole'])],
            CampusSectionProposal::query()->where('campus_id', $item->campus_id)->whereIn('status', CampusSectionProposal::EN_COURS)->exists() => ['Relire les changements proposés', route('admin.rubriques.index', ['recherche' => $item->campus?->public_number])],
            default => null,
        };
        $fait = match ($request->validated('geste')) {
            'creer' => 'École créée et mise en ligne (nº '.$item->campus?->public_number.').',
            'ajouter' => 'Lieu ajouté et mis en ligne (nº '.$item->campus?->public_number.').',
            'rattacher' => 'Relevé rattaché à « '.$item->campus?->institution?->name.' ».',
            'preciser' => 'Question envoyée.',
            'refuser' => 'Refus enregistré.',
            default => 'Réponse enregistrée.',
        };
        $fait .= $item->status === 'rattache' && $item->origin !== 'relais' ? ' Personne n’a reçu d’accès à cette école.' : '';
        $fait .= $item->status === 'rattache' && $item->origin === 'relais' ? $gain->dire($item, $request->user()) : '';
        // Ouvert depuis « À traiter », c'est cette liste qui mène à la suivante, avec ses propres mots.
        $suivant = null;
        if (! Place::portee($request)) {
            $suivant = $this->apres($item, $request->user())->first() ?? $this->aExaminer($request->user())->whereKeyNot($item->id)->first();
            $fait .= ' C’était pour : '.$item->school_name.'.'.($suivant ? '' : $this->fin());
        }

        return ($suivant ? redirect()->route('admin.signalements.examiner', $suivant) : redirect()->route('admin.signalements.index'))
            ->with('status', $fait)->with('suite', $suite);
    }

    /** Ce que cette personne peut examiner maintenant, dans l'ordre de la liste : ni ses propres envois, ni ce qui attend une réponse.
     * @return Builder<SchoolReport>
     */
    private function aExaminer(User $agent): Builder
    {
        return SchoolReport::query()->whereIn('status', ['soumis', 'examen'])
            ->where(fn (Builder $q) => $q->where('origin', 'administration')->orWhere('author_id', '!=', $agent->id)->orWhereNull('author_id'))
            ->oldest()->orderBy('id');
    }

    /** La file est finie. La liste, elle, garde ce qui attend le relais ou, pour ses propres envois, une autre personne. */
    private function fin(): string
    {
        $restent = SchoolReport::query()->whereIn('status', ['soumis', 'examen', 'precision'])->distinct()->pluck('status');

        return match (true) {
            $restent->isEmpty() => ' Il n’y a plus rien à examiner.',
            $restent->all() === ['precision'] => ' Ce qui reste attend une réponse.',
            default => ' Ce qui reste attend une réponse ou une autre personne.',
        };
    }

    /** @return Builder<SchoolReport> */
    private function apres(SchoolReport $item, User $agent): Builder
    {
        return $this->aExaminer($agent)->whereRaw('(created_at, id) > (?, ?)', [$item->getRawOriginal('created_at'), $item->id]);
    }

    /** @return array{rang:?int, total:int, suivant:?SchoolReport} */
    private function place(SchoolReport $item, User $agent): array
    {
        $total = $this->aExaminer($agent)->count();
        $apres = $this->apres($item, $agent);
        $dedans = in_array($item->status, ['soumis', 'examen'], true);

        return ['rang' => $dedans ? $total - $apres->count() : null, 'total' => $total, 'suivant' => $apres->first()];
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
        $propres = $tous->diff([...ReconnaitreEcole::MOTS_COMMUNS, ...ReconnaitreEcole::MOTS_DE_GENRE, 'ecoles']);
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
