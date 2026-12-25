<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Navigation\MenuEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EspaceController extends Controller
{
    public function __construct(private FaireConfirmerPage $confirmation) {}

    public function entree(Request $request, AccesEcoles $acces): View|RedirectResponse
    {
        $fonctions = $acces->fonctions($request->user());
        if ($fonctions->count() === 1) {
            $uniques = $fonctions->first();

            return $uniques->count() === 1 ? redirect()->to($uniques->first()['url']) : to_route('ecole.choisir', $fonctions->keys()->first());
        }

        return view('ecole.entree', ['ecoles' => $acces->etablissements($fonctions), 'fonctions' => $fonctions]);
    }

    public function choisir(Request $request, string $ecole, AccesEcoles $acces): View|RedirectResponse
    {
        $groupes = $acces->fonctions($request->user());
        $fonctions = $groupes->get($ecole);
        abort_if($fonctions === null, 404);
        if ($fonctions->count() === 1) {
            return redirect()->to($fonctions->first()['url']);
        }

        return view('ecole.choisir', ['fonctions' => $fonctions, 'ecole' => Institution::findOrFail($ecole), 'plusieursEcoles' => $groupes->count() > 1]);
    }

    public function espaceSite(Request $request, string $numero, ResoudreMandatSite $resolution, PerimetreScolaire $perimetre): View
    {
        $mandatSouhaite = $request->query('mandat');
        [, $actif] = $resolution->pourEspace($request->user(), $numero, is_string($mandatSouhaite) ? $mandatSouhaite : null);

        return $this->vueEspace($request, $actif, $perimetre);
    }

    public function espace(Request $request, string $mandat, PerimetreScolaire $perimetre): View|RedirectResponse
    {
        $actif = SchoolMembership::query()->disponibles($request->user())->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);
        if (AdressesEcole::siteReference($actif) !== null) {
            return redirect()->to(AdressesEcole::espace($actif));
        }

        return $this->vueEspace($request, $actif, $perimetre);
    }

    public function plusSite(Request $request, string $numero, ResoudreMandatSite $resolution, PerimetreScolaire $perimetre): View
    {
        $mandatSouhaite = $request->query('mandat');
        [, $actif] = $resolution->pourEspace($request->user(), $numero, is_string($mandatSouhaite) ? $mandatSouhaite : null);

        return $this->vuePlus($request, $actif, $perimetre);
    }

    public function plus(Request $request, string $mandat, PerimetreScolaire $perimetre): View|RedirectResponse
    {
        $actif = SchoolMembership::query()->disponibles($request->user())->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);
        $site = AdressesEcole::siteReference($actif);

        return $site !== null
            ? redirect()->to(AdressesEcole::menu($actif, $site)['plus'])
            : $this->vuePlus($request, $actif, $perimetre);
    }

    /** Tout ce que cette fonction peut ouvrir et que les quatre premières entrées ne montrent pas. */
    private function vuePlus(Request $request, SchoolMembership $actif, PerimetreScolaire $perimetre): View
    {
        $compte = $request->user();
        $page = MenuEcole::siteDeLaPage($request, $compte, $actif);
        $ouverts = fn (PermissionEcole $geste) => Campus::query()->visiblesPar($compte, $actif, $geste)->orderBy('label')->orderBy('id')->get();

        return view('ecole.plus', [
            'mandat' => $actif,
            'page' => $page,
            'plusieursSites' => Campus::query()->visiblesPar($compte, $actif)->count() > 1,
            'directeur' => $actif->role === RoleEcole::Directeur,
            'accords' => collect(RubriquePublique::cases())->mapWithKeys(fn (RubriquePublique $section): array => [$section->value => $ouverts($section->permission())])->filter->isNotEmpty(),
            'dossiers' => $perimetre->sites($compte, $actif),
            'archives' => $ouverts(PermissionEcole::GererArchives),
            'affectations' => $ouverts(PermissionEcole::AffecterProfesseur),
        ]);
    }

    private function vueEspace(Request $request, SchoolMembership $actif, PerimetreScolaire $perimetre): View
    {
        $compte = $request->user();
        $peutQuestions = SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions, $actif)->exists();
        $sites = Campus::query()->visiblesPar($compte, $actif)->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('label')->orderBy('id')->get();
        $siteIds = $sites->pluck('id')->all();

        $questionsATraiter = $peutQuestions
            ? SchoolEnquiry::query()->pourDirection($actif)->aTraiterParEcole()->count()
            : 0;
        $questionsNonLues = $peutQuestions
            ? SchoolEnquiry::query()->pourDirection($actif)->nonLusPourEcole()->count()
            : 0;

        $sitesFormations = Campus::query()->publiques()->visiblesPar($compte, $actif, PermissionEcole::ProposerSite)->pluck('id');
        // Ce que NTanova a préparé attend la réponse de l'école : compté à part, montré en premier.
        $aConfirmer = collect([CampusSectionProposal::class, ProgramProposal::class])
            ->flatMap(fn (string $modele) => $modele::query()->whereIn('campus_id', $sitesFormations)->where('status', 'a_confirmer')->pluck('campus_id'))
            ->countBy();

        // Une page pas encore en ligne : l'école la lit en entier avant qu'elle paraisse, et retrouve ici où elle en est.
        $pagesProposees = Campus::query()->visiblesPar($compte, $actif, PermissionEcole::ProposerSite)->where('publication', Publication::Brouillon)->get()
            ->mapWithKeys(fn (Campus $site): array => [$site->id => $this->confirmation->pourEcole($compte, $actif, $site->id)[1] ?? null])->filter();
        $pagesALire = $pagesProposees->filter(fn (CampusPublicationProposal $page): bool => $page->status === 'a_confirmer' && $page->confirmation_due_at->isFuture()
            && ! $this->confirmation->depassee($page, $page->campus));

        // Ces accords suivent un autre droit que les rubriques : seule la personne qui peut les donner les confirme.
        $accordsAConfirmer = collect(RubriquePublique::cases())
            ->flatMap(fn (RubriquePublique $section) => PublicationAgreement::query()->aConfirmer()->where('section', $section)
                ->whereIn('campus_id', Campus::query()->publiques()->visiblesPar($compte, $actif, $section->permission())->select('id'))->orderBy('edition')->get())
            ->filter(fn (PublicationAgreement $accord): bool => $accord->attendEcole())
            ->unique(fn (PublicationAgreement $accord): string => $accord->campus_id.$accord->section->value)->values();

        $precisionsParSite = [];
        $suivisParSite = [];
        if ($siteIds !== []) {
            foreach ($siteIds as $sid) {
                $precisionsParSite[$sid] = CampusSectionProposal::query()->pourEcole()->where('campus_id', $sid)->where('status', 'precision')->count()
                    + ProgramProposal::query()->pourEcole()->where('campus_id', $sid)->where('status', 'precision')->count()
                    + PageProposal::query()->where('campus_id', $sid)->where('status', 'precision')->count();

                $suivisParSite[$sid] = CampusSectionProposal::query()->pourEcole()->where('campus_id', $sid)->whereIn('status', array_diff([...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER], ['a_confirmer']))->count()
                    + ProgramProposal::query()->pourEcole()->where('campus_id', $sid)->whereIn('status', array_diff([...ProgramProposal::EN_COURS, ...ProgramProposal::A_VERIFIER], ['a_confirmer']))->count()
                    + PageProposal::query()->where('campus_id', $sid)->whereIn('status', PageProposal::OUVERTES)->count()
                    + PublicationAgreement::query()->where('campus_id', $sid)->whereIn('status', [...PublicationAgreement::EN_ATTENTE, 'diffuse', 'echec'])->whereNull('closed_at')
                        ->whereNotIn('id', PublicationAgreement::query()->aConfirmer()->select('id'))->count();
            }
        }

        $difficultesDirection = $actif->role === RoleEcole::Directeur
            ? AccessCase::query()->pourDirection($actif)->count()
            : 0;

        return view('ecole.espace', [
            'mandat' => $actif,
            'sitesScolaires' => $perimetre->sites($compte, $actif),
            'sitesFormations' => $sitesFormations,
            'aConfirmer' => $aConfirmer,
            'accordsAConfirmer' => $accordsAConfirmer,
            'pagesProposees' => $pagesProposees,
            'pagesALire' => $pagesALire,
            'peutQuestions' => $peutQuestions,
            'questions' => $questionsATraiter,
            'questionsNonLues' => $questionsNonLues,
            'precisionsParSite' => $precisionsParSite,
            'suivisParSite' => $suivisParSite,
            'difficultesDirection' => $difficultesDirection,
            'sitesArchives' => Campus::query()->visiblesPar($compte, $actif, PermissionEcole::GererArchives)->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('label')->get(),
            'accords' => collect(RubriquePublique::cases())->map(fn ($section) => ['rubrique' => $section, 'sites' => Campus::query()->visiblesPar($compte, $actif, $section->permission())->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('label')->get()]),
            'sites' => $sites,
            'affiches' => $sites->mapWithKeys(fn (Campus $site): array => [$site->id => app(ConfirmerFiche::class)->affiche($site)]),
        ]);
    }
}
