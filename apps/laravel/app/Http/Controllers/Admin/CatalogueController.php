<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\ComparerFiches;
use App\Actions\Ecoles\DeplacerSite;
use App\Actions\Ecoles\DiagnostiquerManquesSite;
use App\Actions\Ecoles\FusionnerBrouillons;
use App\Actions\Ecoles\ReconnaitreEcole;
use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Messages\Formulaire;
use App\Actions\Messages\MenerAUneEcole;
use App\Actions\Pages\AttribuerAdressePublique;
use App\Actions\Pages\NiveauDePage;
use App\Actions\Pages\NoterOui;
use App\Actions\Pages\RenseignementsPublics;
use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\ListesDuCatalogue;
use App\Actions\Pilotage\OuvrirDossier;
use App\Actions\Pilotage\RaconterChangement;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Recherche\TrouverEcole;
use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Models\AdminIntervention;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\SchoolReport;
use App\Support\Demandes\Place;
use App\Support\Enseignement;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

final class CatalogueController extends Controller
{
    private const PAR_PAGE = 20;

    public function index(Request $request, ReconnaitreEcole $reconnaitre, ListesDuCatalogue $listes, RubriquesDuDossier $rubriques): View|RedirectResponse
    {
        $champs = $request->validate([
            'recherche' => 'nullable|string|max:120',
            'statut' => ['nullable', Rule::in(array_map(fn (Publication $p): string => $p->value, Publication::cases()))],
            'liste' => ['nullable', Rule::in(array_keys(ListesDuCatalogue::LISTES))],
        ]);
        $recherche = trim((string) ($champs['recherche'] ?? ''));
        $filtre = array_filter(['statut' => $champs['statut'] ?? null, 'liste' => $champs['liste'] ?? null]);

        $sites = Campus::query()->whereHas('institution')->with('institution:id,name')
            ->when($filtre['statut'] ?? null, fn (Builder $q, string $statut) => $q->where('publication', $statut))
            ->when($filtre['liste'] ?? null, fn (Builder $q, string $liste) => $listes->garder($q, $liste))
            ->when($recherche !== '', fn (Builder $q) => TrouverEcole::filtrer($q, $recherche))
            ->tap(TrouverEcole::ranger(...))
            ->paginate(self::PAR_PAGE)->withQueryString();
        if ($sites->isEmpty() && $sites->total() > 0) {
            // La dernière page a pu se vider depuis : la liste, jamais un écran vide.
            return redirect()->to($sites->url($sites->lastPage()));
        }

        return view('admin.catalogue', [
            ...compact('sites', 'recherche', 'filtre'),
            'manques' => $rubriques->absentsParSite($sites->getCollection()->toBase()),
            // Un nom mal écrit se retrouve comme avant une création. Sous un filtre, l'école est peut-être seulement cachée.
            'proches' => $sites->total() === 0 && $filtre === [] && TexteRecherche::numero($recherche) === null
                ? array_column($reconnaitre->handle(['nom' => $recherche] + $this->cherchee([], null)), 'site') : [],
            // Le dossier et la création ramènent à cette recherche.
            'venue' => array_filter([Place::ECOLES => Place::recherche($request->query())]),
        ]);
    }

    /** Une école, ou un lieu de plus pour une école déjà enregistrée. */
    public function ajouter(Request $request, ReconnaitreEcole $reconnaitre): View
    {
        $champs = $request->validate(['nom' => 'nullable|string|max:160', 'ecole' => 'nullable|uuid', 'recherche_ecole' => 'nullable|string|max:120']);
        $rechercheEcole = trim((string) ($champs['recherche_ecole'] ?? ''));
        $ecole = isset($champs['ecole']) ? Institution::query()->with(['campuses' => fn ($q) => $q->oldest()])->withCount([
            'memberships as acces_partout' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
            'titres as titres_partout' => fn ($q) => $q->whereNull('campus_id')->whereNull('revoked_at'),
        ])->findOrFail($champs['ecole']) : null;

        // Après un envoi qui ressemble à une fiche connue : la même liste, avec ce que la personne a saisi.
        $erreurs = $request->session()->get('errors');
        $proches = $request->old('vues') || ($erreurs instanceof ViewErrorBag && ($erreurs->getBag('default')->has('reponse') || $erreurs->getBag('default')->has('raison')))
            ? $reconnaitre->handle($this->cherchee($request->old(), $ecole)) : [];
        $message = $this->message($request);

        return view('admin.ajouter-ecole', [
            ...compact('ecole', 'proches', 'message', 'rechercheEcole'),
            'nom' => (string) ($champs['nom'] ?? ''),
            'venue' => array_filter([Place::ECOLES => Place::recherche($request->query(Place::ECOLES))]),
            // Sans recherche, seulement les écoles qu'aucune liste ne montre : elles n'ont encore aucun lieu.
            'etablissements' => $ecole || $proches || $message ? null : Institution::query()->withCount('campuses as lieux')
                ->when($rechercheEcole === '', fn (Builder $q) => $q->whereDoesntHave('campuses'),
                    fn (Builder $q) => $q->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [TexteRecherche::normaliser($rechercheEcole)]))
                ->orderByRaw(TexteRecherche::sql('name'))->orderBy('id')->paginate(self::PAR_PAGE, ['*'], 'page_ecole')->withQueryString()->fragment('autre-lieu'),
        ]);
    }

    /** Le message qui a ouvert cette création. Les niveaux se saisissent ensuite sur la fiche : ils sont rappelés ici.
     * @return ?array{reference:string,niveaux:string}
     */
    private function message(Request $request): ?array
    {
        $reference = $request->old('message');
        $message = is_string($reference) && $request->user()->traiteLesMessages() ? PublicRequest::query()->where('kind', 'absente')->find($reference) : null;

        return $message ? ['reference' => $message->id,
            'niveaux' => implode(', ', array_intersect_key(Formulaire::NIVEAUX, array_flip($message->contenu()['niveaux'] ?? [])))] : null;
    }

    /**
     * @param  array<string,mixed>  $champs
     * @return array{nom:string, ville:?string, quartier:?string, libelle:?string, position:null, numeros:list<string>, ecole:?Institution}
     */
    private function cherchee(array $champs, ?Institution $ecole): array
    {
        return ['nom' => (string) ($champs['nom'] ?? ''), 'ville' => $champs['ville'] ?? null, 'quartier' => $champs['quartier'] ?? null,
            'libelle' => $champs['libelle'] ?? null, 'position' => null, 'numeros' => [], 'ecole' => $ecole];
    }

    /** @param array<string,mixed> $champs */
    private function cle(array $champs, ?Institution $ecole): string
    {
        $dit = fn (string $nom): ?string => trim((string) ($champs[$nom] ?? '')) ?: null;

        return ReconnaitreEcole::cle($ecole->name ?? (string) $dit('nom'), $dit('ville'), $dit('quartier'), $dit('libelle'));
    }

    public function site(
        Request $request,
        Campus $site,
        DiagnostiquerManquesSite $diagnostiquer,
        SimulerOperationStructurelle $simulateur,
        NiveauDePage $calcul,
        NoterOui $noterOui,
        VerifierRepresentationSite $representation,
        OuvrirDossier $dossier,
        RaconterChangement $raconter,
        ReconnaitreEcole $reconnaitre,
        DeplacerSite $deplacer,
        FusionnerBrouillons $fusionner,
        ComparerFiches $comparer,
    ): View {
        $site->load('institution');
        // Avant tout le reste : la page publique et le diagnostic lisent les mêmes formations, une seule fois.
        RenseignementsPublics::charger($site);

        $peutVoirContactsPrives = $request->user()->voitContactsPrives();

        $signalements = SchoolReport::query()
            ->where('campus_id', $site->id)
            ->when($peutVoirContactsPrives, fn ($q) => $q->with('contacts'))
            ->latest('created_at')
            ->limit(25)
            ->get();

        $rubriques = CampusSectionProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(15)->get();
        $formations = ProgramProposal::query()->with('formation')->where('campus_id', $site->id)->latest('updated_at')->limit(15)->get();
        $horaires = PageProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();
        $accords = PublicationAgreement::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();
        $publications = CampusPublicationProposal::query()->where('campus_id', $site->id)->latest('updated_at')->limit(10)->get();

        // Les derniers changements, tous confondus : ce qui a changé, qui l'a fait, où il en est.
        $changements = collect($raconter->handle(collect([...$rubriques, ...$formations, ...$horaires, ...$accords, ...$publications])->sortByDesc('updated_at')->take(8)
            ->concat(array_values(RaconterChangement::decisionsDuSite($site)))->values()->all(), $request->user()))->sortByDesc('quand')->take(8)->values();

        $distinction = Activity::query()->where('log_name', 'ecoles')->where('event', 'ecole_distincte')
            ->where('subject_type', $site->getMorphClass())->where('subject_id', $site->id)->first()?->getProperty('raison');
        $diagnostic = $diagnostiquer->evaluer($site);

        $adresse = $request->validate([
            'demande' => ['nullable', 'string', 'regex:'.DemandesATraiter::CLE], 'suite' => ['nullable', 'string', 'regex:'.DemandesATraiter::CLE],
            'page' => 'nullable|integer|min:1',
        ]);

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
            ->when($simTerme !== '', fn ($q) => $q->where(fn ($ou) => $ou->whereHas('institution', fn ($e) => $e->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$simTerme]))
                ->orWhereRaw('strpos('.TexteRecherche::sql("coalesce(city,'') || ' ' || coalesce(label,'')").', ?) > 0', [$simTerme])))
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

        // Déplacer ce lieu pour de vrai : les deux côtés, ce qui change, et le retour s'il est encore possible.
        $arrivee = $simulation !== null && $simOperation === 'transferer_site' ? $cibleInstitution->loadMissing('campuses') : null;
        $peutDeplacer = $request->user()->peutEnInterne('publier');
        $deplacement = [
            'arrivee' => $arrivee,
            'lieux' => $arrivee ? $reconnaitre->lieux($arrivee, $site) : [],
            'changements' => $arrivee ? DeplacerSite::changements($site, $arrivee) : [],
            'retour' => $peutDeplacer ? $deplacer->retour($site) : null,
        ];

        // Réunir deux fiches : ce que chacune dit, ce qui a déjà été payé, et le retour s'il est encore possible.
        $autre = $simulation !== null && $simOperation === 'fusionner_sites' && $cibleSite->id !== $site->id ? $cibleSite : null;
        $fusion = [
            'reste' => $autre,
            ...($autre ? $comparer->handle($site, $autre, $peutVoirContactsPrives) + ['gains' => FusionnerBrouillons::gains([$site->id, $autre->id]), 'photos' => $reconnaitre->photos([$site->id, $autre->id])] : []),
            'retour' => $peutDeplacer ? $fusionner->retour($site) : null,
        ];

        $peutNoterOui = $request->user()->peutEnInterne('publier_sans_compte');
        $publiee = $site->publication === Publication::Publiee && $site->public_number !== null;
        $niveau = $publiee ? $calcul->de($site) : null;
        $suite = $publiee ? [
            'aUnCompte' => $representation->aUnCompte($site),
            'obstacle' => $noterOui->obstacle($site),
            'preuve' => $noterOui->preuve($site, $request->user()),
            'perdu' => $niveau->oui ? null : $calcul->perdu($site),
            'change' => collect([$rubriques, $formations, $accords])->flatten(1)->max('published_at'),
        ] : [];

        $interventions = AdminIntervention::query()
            ->where('institution_id', $site->institution_id)
            ->with('admin:id,name')
            ->latest('started_at')
            ->limit(5)
            ->get();

        return view('admin.catalogue-site', $dossier->handle($site, $request->user(), $request, $adresse) + compact(
            'peutNoterOui',
            'niveau',
            'suite',
            'site',
            'peutVoirContactsPrives',
            'signalements',
            'changements',
            'diagnostic',
            'distinction',
            'simOperation',
            'simRecherche',
            'ciblesEcoles',
            'ciblesSites',
            'simulation',
            'peutDeplacer',
            'deplacement',
            'fusion',
            'interventions',
        ));
    }

    public function creer(Request $request, ReconnaitreEcole $reconnaitre, MenerAUneEcole $messages, AttribuerAdressePublique $adresser): RedirectResponse
    {
        $reference = $request->validate(['message' => ['nullable', 'string', 'max:11']])['message'] ?? null;
        $venue = array_filter([Place::ECOLES => Place::recherche($request->query(Place::ECOLES))]);
        if ($choix = ReconnaitreEcole::choix($request->input('reponse'))) {
            if ($reference !== null && $choix['geste'] === 'meme') {
                return $this->retourAuMessage(DB::transaction(function () use ($request, $messages, $reference, $choix): PublicRequest {
                    $message = $messages->reserver($request->user(), $reference);

                    return $message->campus_id ? $message : $messages->rattacher($request->user(), $message, $choix['site'], creee: false);
                }, 3), 'Rien n’a été créé : cette école est déjà enregistrée.');
            }

            return $choix['geste'] === 'meme'
                ? to_route('admin.catalogue.site', ['site' => $choix['site']] + $venue)->with('status', 'Rien n’a été créé : cette école est déjà enregistrée.')
                : to_route('admin.catalogue.ajouter', ['ecole' => $choix['site']->institution_id] + $venue)->with('status', 'Ajoute un lieu à '.$choix['site']->institution?->name.' : vérifie l’adresse, puis enregistre.')
                    ->withInput($request->except(['institution_id', 'nom', 'type', 'reponse', 'raison', 'vues', 'portee', 'envoi', '_token']));
        }
        $champs = $request->validate([
            'institution_id' => ['nullable', 'uuid'],
            'nom' => ['required_without:institution_id', 'nullable', 'string', 'max:160'],
            'type' => ['required_without:institution_id', 'nullable', Rule::in(array_keys(Enseignement::TYPES))],
            'libelle' => ['nullable', 'string', 'max:120'],
            'ville' => ['required', 'string', 'max:120'],
            'quartier' => ['nullable', 'string', 'max:120'],
            'repere' => ['nullable', 'string', 'max:250'],
            'source_origin' => ['nullable', Rule::in(array_keys(CampusPublicationProposal::ORIGINES))],
            'source_label' => ['nullable', 'string', 'max:200'],
            'source_reference' => ['nullable', 'string', 'max:500'],
            'source_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Brazzaville')->toDateString()],
            'envoi' => ['nullable', 'uuid'],
            'portee' => ['sometimes', 'accepted'],
            ...ReconnaitreEcole::REPONSE,
        ], [
            'nom.required_without' => 'Écris le nom de l’école.',
            'type.required_without' => 'Choisis le type d’école.',
            'ville.required' => 'Écris la ville.',
        ]);

        try {
            $fait = DB::transaction(function () use ($request, $champs, $reconnaitre, $messages, $reference, $adresser): Campus|PublicRequest {
                $message = $reference !== null ? $messages->reserver($request->user(), $reference) : null;
                if ($message?->campus_id) {
                    return $message;
                }
                ReconnaitreEcole::attendreSonTour();
                $existante = ! empty($champs['institution_id']) ? Institution::query()->findOrFail($champs['institution_id']) : null;
                // Un double appui envoie deux fois le même brouillon : le second trouve celui du premier.
                $deja = isset($champs['envoi']) ? Campus::withTrashed()->find($champs['envoi']) : null;
                if ($deja && ! $deja->trashed() && $deja->registration_key === $this->cle($champs, $existante)) {
                    return $deja;
                }
                $proches = $reconnaitre->exiger($this->cherchee($champs, $existante), $champs);
                $ecole = ! empty($champs['institution_id'])
                    ? Institution::query()->lockForUpdate()->findOrFail($champs['institution_id'])
                    : Institution::create(['name' => trim((string) $champs['nom']), 'kind' => (string) $champs['type']]);

                // Contrôle harmonisé avec ExaminerSignalement::identifier : un mandat ou titre global couvrirait le nouveau site.
                if (! empty($champs['institution_id'])
                    && ($ecole->memberships()->whereNull('campus_id')->whereNull('revoked_at')->exists()
                        || $ecole->titres()->whereNull('campus_id')->whereNull('revoked_at')->exists())
                    && ! ($champs['portee'] ?? false)) {
                    throw ValidationException::withMessages([
                        'portee' => 'Vérifie d’abord qui a déjà accès à toute l’école.',
                    ]);
                }

                $site = new Campus;
                if (isset($champs['envoi']) && ! $deja) {
                    $site->id = $champs['envoi'];
                }
                $site->institution_id = $ecole->id;
                $site->label = isset($champs['libelle']) && trim((string) $champs['libelle']) !== '' ? trim((string) $champs['libelle']) : null;
                $site->city = trim($champs['ville']);
                $site->district = isset($champs['quartier']) && trim((string) $champs['quartier']) !== '' ? trim((string) $champs['quartier']) : null;
                $site->landmark = Str::squish((string) ($champs['repere'] ?? '')) ?: null;
                $site->publication = Publication::Publiee;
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
                $site->registration_key = $this->cle($champs, $existante);
                $site->setRelation('institution', $ecole);
                $adresser->handle($site);
                $site->save();

                activity('ecoles')->causedBy($request->user())->performedOn($site)->event('creation_catalogue')
                    ->withProperties(['ecole' => $ecole->id, 'numero' => $site->public_number])->log('Site créé et mis en ligne au catalogue');
                $reconnaitre->tracer($request->user(), $site, $proches, (string) ($champs['raison'] ?? ''));

                return $message ? $messages->rattacher($request->user(), $message, $site, creee: true) : $site;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'campuses_registration_key_unique')) {
                throw $e;
            }
            throw ValidationException::withMessages(['nom' => 'Cette école est déjà enregistrée à cet endroit.']);
        }

        return $fait instanceof PublicRequest
            ? $this->retourAuMessage($fait, 'Ce message a son école. Elle est en ligne : tu peux compléter sa page publique.')
            : to_route('admin.catalogue.site', ['site' => $fait] + $venue)->with('status', empty($champs['institution_id'])
                ? 'École ajoutée et mise en ligne : '.$fait->institution?->name.' (nº '.$fait->public_number.').' : 'Lieu ajouté et mis en ligne : '.$fait->nomEtVille().' (nº '.$fait->public_number.').');
    }

    private function retourAuMessage(PublicRequest $message, string $fait): RedirectResponse
    {
        return to_route('admin.messages.detail', $message)->with('status', $fait.MenerAUneEcole::suite($message));
    }
}
