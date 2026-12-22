<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\DiagnostiquerManquesSite;
use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Actions\Recherche\TexteRecherche;
use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\RelayMission;
use App\Models\SchoolReport;
use App\Support\Enseignement;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogueController extends Controller
{
    public function index(Request $request): View
    {
        $champs = $request->validate([
            'recherche' => 'nullable|string|max:120',
            'statut' => ['nullable', Rule::in(array_map(fn (Publication $p): string => $p->value, Publication::cases()))],
            'recherche_ecole' => 'nullable|string|max:120',
            'institution_id' => 'nullable|uuid',
        ]);
        $recherche = trim((string) ($champs['recherche'] ?? ''));
        $statut = (string) ($champs['statut'] ?? '');
        $rechercheEcole = trim((string) ($champs['recherche_ecole'] ?? ''));
        $ecoleSelectionneeId = (string) ($request->old('institution_id') ?? ($champs['institution_id'] ?? ''));

        $termeSite = TexteRecherche::normaliser($recherche);
        $sites = Campus::query()->whereHas('institution')->with('institution:id,name,kind')
            ->when($statut !== '', fn ($q) => $q->where('publication', $statut))
            ->when($recherche !== '', function ($q) use ($recherche, $termeSite): void {
                $q->where(function ($choix) use ($recherche, $termeSite): void {
                    if (ctype_digit($recherche)) {
                        $choix->whereRaw('public_number::text = ?', [$recherche]);
                    }
                    if ($termeSite !== '') {
                        $choix->orWhereRaw('strpos('.TexteRecherche::sql("coalesce(city,'') || ' ' || coalesce(district,'') || ' ' || coalesce(neighbourhood,'') || ' ' || coalesce(label,'')").', ?) > 0', [$termeSite])
                            ->orWhereHas('institution', fn ($ecole) => $ecole->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$termeSite]));
                    }
                });
            })
            ->orderByDesc('updated_at')->orderBy('id')
            ->paginate(15)->withQueryString();

        $termeEcole = TexteRecherche::normaliser($rechercheEcole);
        $etablissements = Institution::query()
            ->withCount([
                'campuses as nb_sites',
                'memberships as mandats_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
                'titres as promoteurs_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
            ])
            ->when($termeEcole !== '', fn ($q) => $q->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$termeEcole]))
            ->orderBy('name')->orderBy('id')
            ->paginate(20, ['*'], 'page_ecole')->withQueryString();

        $ecoleSelectionnee = $ecoleSelectionneeId !== '' && Str::isUuid($ecoleSelectionneeId)
            ? Institution::query()->withCount([
                'memberships as mandats_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
                'titres as promoteurs_globaux' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
            ])->find($ecoleSelectionneeId)
            : null;

        return view('admin.catalogue', compact('sites', 'recherche', 'statut', 'etablissements', 'rechercheEcole', 'ecoleSelectionnee'));
    }

    public function site(
        Request $request,
        Campus $site,
        DiagnostiquerManquesSite $diagnostiquer,
        SimulerOperationStructurelle $simulateur,
    ): View {
        $site->load(['institution', 'cycles' => fn ($q) => $q->actifs(), 'programs' => fn ($q) => $q->actifs()]);

        $peutVoirContactsPrives = $request->user()->roles()
            ->whereIn('name', ['administrateur', 'fondateur'])
            ->where('guard_name', 'web')
            ->exists();

        $signalements = SchoolReport::query()
            ->where('campus_id', $site->id)
            ->when($peutVoirContactsPrives, fn ($q) => $q->with('contacts'))
            ->latest('created_at')
            ->limit(25)
            ->get();

        $rubriques = CampusSectionProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(15)->get();
        $formations = ProgramProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(15)->get();
        $horaires = PageProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();
        $accords = PublicationAgreement::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();
        $publications = CampusPublicationProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();
        $missions = RelayMission::query()->with('relais:id,name')->where('campus_id', $site->id)->latest('created_at')->limit(10)->get();

        $diagnostic = $diagnostiquer->evaluer($site);

        // Simulation structurelle en lecture seule (aucune écriture en base)
        $simChamps = $request->validate([
            'sim_operation' => ['nullable', Rule::in(array_keys(SimulerOperationStructurelle::OPERATIONS))],
            'sim_cible_ecole' => 'nullable|uuid',
            'sim_cible_site' => 'nullable|uuid',
            'sim_recherche' => 'nullable|string|max:120',
        ]);
        $simOperation = (string) ($simChamps['sim_operation'] ?? '');
        $simRecherche = trim((string) ($simChamps['sim_recherche'] ?? ''));
        $simTerme = TexteRecherche::normaliser($simRecherche);

        $ciblesEcoles = Institution::query()
            ->whereKeyNot($site->institution_id)
            ->when($simTerme !== '', fn ($q) => $q->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$simTerme]))
            ->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name']);

        $ciblesSites = Campus::query()
            ->whereKeyNot($site->id)->whereHas('institution')->with('institution:id,name')
            ->when($simTerme !== '', fn ($q) => $q->whereHas('institution', fn ($e) => $e->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$simTerme]))
                ->orWhereRaw('strpos('.TexteRecherche::sql("coalesce(city,'') || ' ' || coalesce(label,'')").', ?) > 0', [$simTerme]))
            ->orderByDesc('updated_at')->orderBy('id')->limit(20)->get();

        $simulation = null;
        if ($simOperation !== '') {
            $cibleInstitution = ! empty($simChamps['sim_cible_ecole']) ? Institution::query()->find($simChamps['sim_cible_ecole']) : null;
            $cibleSite = ! empty($simChamps['sim_cible_site']) ? Campus::query()->with('institution')->find($simChamps['sim_cible_site']) : null;
            if ($simOperation === 'scinder_etablissement'
                || ($simOperation === 'transferer_site' && $cibleInstitution !== null)
                || ($simOperation === 'fusionner_sites' && $cibleSite !== null)) {
                $simulation = $simulateur->simuler($site, $simOperation, $cibleInstitution, $cibleSite);
            }
        }

        return view('admin.catalogue-site', compact(
            'site',
            'peutVoirContactsPrives',
            'signalements',
            'rubriques',
            'formations',
            'horaires',
            'accords',
            'publications',
            'missions',
            'diagnostic',
            'simOperation',
            'simRecherche',
            'ciblesEcoles',
            'ciblesSites',
            'simulation',
        ));
    }

    public function creer(Request $request): RedirectResponse
    {
        $champs = $request->validate([
            'institution_id' => ['nullable', 'uuid'],
            'nom' => ['required_without:institution_id', 'nullable', 'string', 'max:160'],
            'type' => ['required_without:institution_id', 'nullable', Rule::in(array_keys(Enseignement::TYPES))],
            'libelle' => ['nullable', 'string', 'max:120'],
            'ville' => ['required', 'string', 'max:120'],
            'quartier' => ['nullable', 'string', 'max:120'],
            'source_origin' => ['nullable', Rule::in(array_keys(CampusPublicationProposal::ORIGINES))],
            'source_label' => ['nullable', 'string', 'max:200'],
            'source_reference' => ['nullable', 'string', 'max:500'],
            'source_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Brazzaville')->toDateString()],
            'compare' => ['accepted'],
            'portee' => ['sometimes', 'accepted'],
        ], [
            'compare.accepted' => 'Vérifiez d’abord que l’école ou ce site n’existe pas déjà dans le catalogue.',
        ]);

        try {
            $site = DB::transaction(function () use ($request, $champs): Campus {
                $ecole = ! empty($champs['institution_id'])
                    ? Institution::query()->lockForUpdate()->findOrFail($champs['institution_id'])
                    : Institution::create(['name' => trim((string) $champs['nom']), 'kind' => (string) $champs['type']]);

                // Contrôle harmonisé avec ExaminerSignalement::identifier : un mandat ou titre global couvrirait le nouveau site.
                if (! empty($champs['institution_id'])
                    && ($ecole->memberships()->whereNull('campus_id')->whereNull('revoked_at')->exists()
                        || $ecole->titres()->whereNull('campus_id')->whereNull('revoked_at')->exists())
                    && ! ($champs['portee'] ?? false)) {
                    throw ValidationException::withMessages([
                        'portee' => 'Vérifiez les droits existants sur tout l’établissement avant l’ajout.',
                    ]);
                }

                $site = new Campus;
                $site->institution_id = $ecole->id;
                $site->label = isset($champs['libelle']) && trim((string) $champs['libelle']) !== '' ? trim((string) $champs['libelle']) : null;
                $site->city = trim($champs['ville']);
                $site->district = isset($champs['quartier']) && trim((string) $champs['quartier']) !== '' ? trim((string) $champs['quartier']) : null;
                $site->publication = Publication::Brouillon;
                $site->origin = ($champs['source_origin'] ?? null) === 'relais' ? 'relais' : 'administration';
                if (! empty($champs['source_origin'])) {
                    $site->profile_source = (string) $champs['source_origin'];
                }
                if (! empty($champs['source_date'])) {
                    $site->profile_declared_on = (string) $champs['source_date'];
                }
                $provenance = array_filter([
                    'origin' => $champs['source_origin'] ?? null,
                    'source_label' => isset($champs['source_label']) && trim((string) $champs['source_label']) !== '' ? trim((string) $champs['source_label']) : null,
                    'source_reference' => isset($champs['source_reference']) && trim((string) $champs['source_reference']) !== '' ? trim((string) $champs['source_reference']) : null,
                    'source_date' => $champs['source_date'] ?? null,
                ], fn (mixed $v): bool => $v !== null);
                if ($provenance !== []) {
                    $provenance['saisi_le'] = now('Africa/Brazzaville')->toDateString();
                    $provenance['saisi_par'] = $request->user()->id;
                    $site->provenance_notes = [$provenance];
                }
                $cle = array_map(fn (?string $v): string => Str::slug($v ?? ''), [$ecole->name, $site->city, $site->district, $site->label]);
                $site->registration_key = hash('sha256', implode('|', $cle));
                $site->save();

                activity('ecoles')->causedBy($request->user())->performedOn($site)->event('creation_catalogue')
                    ->withProperties(['ecole' => $ecole->id])->log('Site créé au catalogue (brouillon)');

                return $site;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'campuses_registration_key_unique')) {
                throw $e;
            }
            throw ValidationException::withMessages(['nom' => 'Un site identique existe déjà pour cet établissement et ce lieu.']);
        }

        return to_route('admin.catalogue.index')->with('status', 'Site ajouté en brouillon ('.$site->displayName().').');
    }
}
