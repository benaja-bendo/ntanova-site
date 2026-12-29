<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ElementFormation;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\LignesDeMaPage;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\RefusRecus;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Trafic\ClicsFiche;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Demandes\Place;
use App\Support\Enseignement;
use App\Support\InterventionAdmin;
use App\Support\TelephoneCongo;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as Modeles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MaPageController extends Controller
{
    private const DIRECTION = 'C’est la direction de toute l’école qui s’en occupe.';

    private const SANS_DIRECTION = 'C’est à la direction de l’école, mais personne ne la représente encore ici.';

    public function __construct(
        private ProposerRubrique $proposer,
        private ResoudreMandatSite $resolution,
        private PageProposeeController $proposee,
        private NumeroEnseigne $enseigne,
        private VerifierRepresentationSite $representation = new VerifierRepresentationSite,
    ) {}

    public function hub(Request $request): View|RedirectResponse|Response
    {
        $acteur = $request->user();
        if (InterventionAdmin::active($request, $acteur) === null && ($avantLaMiseEnLigne = $this->proposee->voir($request))) {
            return $avantLaMiseEnLigne;
        }
        [$site, $mandat, $ancienneUrl] = $this->resoudre($request);
        if ($ancienneUrl && $mandat !== null && $site->public_number) {
            return redirect()->to(AdressesEcole::maPage($site, $mandat));
        }
        $estIntervention = $mandat !== null && $mandat->estIntervention();
        $site->loadMissing([
            'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'),
            'programs' => fn ($q) => $q->actifs()->orderBy('title'),
            'fees' => fn ($q) => $q->actifs(),
            'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
            'institution.media' => fn ($q) => $q->actifs()->orderBy('id'),
        ]);

        $rubriquesOuvertes = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])
            ->when($mandat && ! $estIntervention, fn ($q) => $q->pourEcole())
            ->orderByDesc('urgent')->latest()->get();
        // Ce qui est en ligne se dit pareil, que l'école ou NTanova l'ait demandé.
        $rubriquesPubliees = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...CampusSectionProposal::A_VERIFIER, 'constatee'])->get();

        $formationsSuivies = ProgramProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat && ! $estIntervention, fn ($q) => $q->whereNotNull('proposed_at'))
            ->latest()->get();
        $formationsPubliees = ProgramProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...ProgramProposal::A_VERIFIER, 'constatee'])->get();

        $horairesSuivis = PageProposal::query()->where('campus_id', $site->id)->ouvertes()->latest()->get();
        $horairesPublies = PageProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...PageProposal::A_VERIFIER, 'constatee'])->get();

        // Un accord noté par NTanova attend l'école dès qu'elle a un compte : il n'est plus à vérifier chez NTanova.
        $accordsNotes = PublicationAgreement::query()->where('campus_id', $site->id)->aConfirmer()->latest()->get()
            ->filter(fn (PublicationAgreement $a): bool => $a->attendEcole())->values();
        $accordsEnCours = PublicationAgreement::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereKeyNot($accordsNotes->modelKeys()))
            ->whereIn('status', PublicationAgreement::EN_ATTENTE)->latest()->get();
        $accordsAVerifier = PublicationAgreement::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereKeyNot($accordsNotes->modelKeys()))
            ->whereIn('status', ['diffuse', 'echec'])->whereNull('closed_at')->latest()->get();
        $accordsActifs = PublicationAgreement::query()->where('campus_id', $site->id)
            ->affiches()->get();

        $estPubliee = $site->publication === Publication::Publiee && $site->public_number !== null;
        $retraitsUrgents = $this->retraitsUrgents($site);
        $peutCommun = $mandat === null || $this->proposer->peutCommun($acteur, $site, $mandat);
        $peut = fn (RubriquePublique $section): bool => $estIntervention || ($mandat !== null
            && Campus::query()->visiblesPar($acteur, $mandat, $section->permission())->whereKey($site->id)->exists());
        $peutRepondre = [RubriquePublique::Telephone->value => $peut(RubriquePublique::Telephone), RubriquePublique::Frais->value => $peut(RubriquePublique::Frais)];
        // Un prix ou un numéro pas encore paru ne se lit qu'avec le droit de le donner.
        $lisible = fn (PublicationAgreement $accord): bool => $mandat === null || $estIntervention || $peutRepondre[$accord->section->value];

        // L'école répond en tête de page à ce que NTanova a préparé. Ce n'est pas une demande que NTanova vérifie.
        $attendEcole = fn (CampusSectionProposal|ProgramProposal $item): bool => $item->status === 'a_confirmer';
        $aConfirmer = $rubriquesOuvertes->toBase()->concat($formationsSuivies)->filter($attendEcole)->values();
        $accordsAConfirmer = $accordsNotes->filter($lisible)->values();

        $refus = array_values(array_filter(app(RefusRecus::class)->pour($site, $mandat), fn (array $dernier): bool => ! $dernier['item'] instanceof PublicationAgreement || $lisible($dernier['item'])));
        $enCours = $rubriquesOuvertes->toBase()->whereIn('status', CampusSectionProposal::EN_COURS)
            ->concat($formationsSuivies->whereNotIn('status', ProgramProposal::A_VERIFIER))->concat($horairesSuivis->whereIn('status', PageProposal::EN_COURS))
            ->concat($accordsEnCours->filter($lisible))->reject(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $mandat !== null && $item->status === 'a_confirmer')->values();
        $publiees = $rubriquesPubliees->toBase()->concat($formationsPubliees)->concat($horairesPublies)->concat($accordsActifs);

        $desaccord = DesaccordOuvert::sur($site);
        $presentation = app(PresenterSite::class)->handle($site, []);
        $groupes = app(LignesDeMaPage::class)->pour($site, $desaccord, $mandat !== null, $estPubliee, $enCours, $publiees,
            [...$aConfirmer->map(LignesDeMaPage::rubrique(...))->all(), ...($mandat ? $accordsAConfirmer : $accordsNotes)->map(LignesDeMaPage::rubrique(...))->all()],
            $refus, $this->gestes($acteur, $site, $mandat, $estPubliee, $peutRepondre, $peutCommun));

        // Complétude calculée uniquement sur les rubriques actives.
        $toutesLignes = array_merge(...array_values($groupes));
        $actives = array_values(array_filter($toutesLignes, fn (array $ligne): bool => $site->optionActive($ligne['cle'])));
        $remplies = count(array_filter($actives, fn (array $ligne): bool => $ligne['valeur'] !== null));
        $completude = [
            'remplies' => $remplies,
            'total' => count($actives),
            'pourcent' => count($actives) > 0 ? (int) round(($remplies / count($actives)) * 100) : 100,
        ];

        $suivisUnifies = $this->unifierSuivis($site, $desaccord, $mandat, $mandat ? $rubriquesOuvertes->reject($attendEcole) : $rubriquesOuvertes,
            $mandat ? $formationsSuivies->reject($attendEcole) : $formationsSuivies, $horairesSuivis,
            $accordsEnCours->concat($accordsAVerifier)->filter($lisible));
        // L'école lit d'abord ce qui lui est revenu ; chaque refus sort de la liste quand elle y a répondu.
        $suivisUnifies = [...($mandat ? array_map(fn (array $dernier): array => $this->ligneDeRefus($dernier, $site), $refus) : []), ...$suivisUnifies];

        // Ce qu'un retrait urgent masque déjà ne se propose pas à un second retrait.
        $logo = $site->institution->media->firstWhere('kind', 'logo');
        $mediasRetirables = $site->media->concat($peutCommun && $logo ? collect([$logo]) : collect())
            ->reject(fn (CampusMedia $media): bool => $retraitsUrgents->contains('target_key', $media->id));
        $telephoneRetirable = collect([$accordsActifs->firstWhere('section', RubriquePublique::Telephone)?->payload['numero'], $site->public_phone, $this->enseigne->public($site)])
            ->first(fn (?string $numero): bool => filled($numero) && ! $retraitsUrgents->contains('target_key', TelephoneCongo::normaliser($numero)));

        if ($mandat === null) {
            activity('assistance_page')->causedBy($acteur)->performedOn($site)->event('ouvrir_preparation')
                ->withProperties(['publication' => $site->publication->value])
                ->log('Ouverture de la préparation de page sous identité NTanova');
        }

        $preuveTelephone = $mandat !== null && $peutRepondre[RubriquePublique::Telephone->value]
            ? app(AccordDePublication::class)->preuve($site, $mandat, RubriquePublique::Telephone)
            : null;

        return view('ecole.ma-page', [
            'site' => $site,
            'mandat' => $mandat,
            'estIntervention' => $estIntervention,
            'modeDirect' => $site->peutPublierDirectement($estIntervention),
            'optionsPage' => $site->optionsPage(),
            'presentation' => $presentation,
            'completude' => $completude,
            'peutCommun' => $peutCommun,
            'peutRepondre' => $peutRepondre,
            'preuveTelephone' => $preuveTelephone,
            'groupes' => $groupes,
            'estPubliee' => $estPubliee,
            'trafic' => $estPubliee && $mandat && ! $estIntervention && $mandat->role === RoleEcole::Directeur
                ? app(ClicsFiche::class)->pourDirection($site) : null,
            'peutPublierFondateur' => $mandat === null && $acteur->peutEnInterne('publier_sans_compte'),
            'blocageRepresentation' => $mandat === null ? $this->representation->blocage($site)['motif'] ?? null : null,
            'ecoleConfirme' => $mandat === null && $this->representation->ecoleConfirme($site),
            'peutConfirmer' => $mandat !== null && ! $estIntervention && $mandat->role === RoleEcole::Directeur,
            'affiche' => app(ConfirmerFiche::class)->affiche($site),
            'masques' => $this->ditCeQuiEstMasque($site, $retraitsUrgents, $mandat !== null, $estPubliee),
            'mediasRetirables' => $mediasRetirables,
            'nomsDesPhotos' => CampusMedia::noms($mediasRetirables),
            'telephoneRetirable' => $telephoneRetirable,
            'aConfirmer' => $mandat && ! $estIntervention ? $aConfirmer : collect(),
            'accordsAConfirmer' => $mandat && ! $estIntervention ? $accordsAConfirmer : collect(),
            'suivisUnifies' => $suivisUnifies,
            'etatPage' => $mandat ? $this->etatDeLaPage($enCours, $publiees, $desaccord, $site->peutPublierDirectement($estIntervention)) : null,
            'lieux' => $mandat ? $this->lieux($acteur, $mandat) : collect(),
            'retraitOuvert' => $request->old('rubrique') ?? $request->query('retrait'),
        ]);
    }

    public function apercu(Request $request, PresenterSite $presenter): View|RedirectResponse
    {
        [$site, $mandat, $ancienneUrl] = $this->resoudre($request);
        if ($ancienneUrl && $mandat !== null && $site->public_number) {
            return redirect()->to(AdressesEcole::apercuFamille($site, $mandat));
        }

        $choix = $this->selection($request);
        $propositionId = $request->query('proposition');
        $candidat = null;
        if (is_string($propositionId) && Str::isUuid($propositionId)) {
            $candidat = CampusSectionProposal::query()
                ->where('campus_id', $site->id)
                ->when($mandat, fn ($q) => $q->pourEcole())
                ->find($propositionId);
        }

        $siteRendu = $site;
        if ($candidat && $candidat->operation === 'enregistrer') {
            $siteRendu = clone $site;
            $apres = $candidat->payload['apres'] ?? [];
            if ($candidat->section === 'localisation') {
                $siteRendu->city = $apres['city'] ?? $siteRendu->city;
                $siteRendu->district = $apres['district'] ?? $siteRendu->district;
                $siteRendu->neighbourhood = $apres['neighbourhood'] ?? $siteRendu->neighbourhood;
                $siteRendu->landmark = $apres['landmark'] ?? $siteRendu->landmark;
                $siteRendu->latitude = $apres['latitude'] ?? $siteRendu->latitude;
                $siteRendu->longitude = $apres['longitude'] ?? $siteRendu->longitude;
            } elseif ($candidat->section === 'mot_direction') {
                $siteRendu->statement_body = $apres['statement_body'] ?? $siteRendu->statement_body;
                $siteRendu->statement_stated_on = $apres['statement_stated_on'] ?? $siteRendu->statement_stated_on;
            } elseif ($candidat->section === 'enseignement') {
                $siteRendu->curriculum_note = $apres['curriculum_note'] ?? $siteRendu->curriculum_note;
                $siteRendu->teaching_languages = $apres['teaching_languages'] ?? $siteRendu->teaching_languages;
                $siteRendu->shifts = $apres['shifts'] ?? $siteRendu->shifts;
            } elseif ($candidat->section === 'equipements') {
                $siteRendu->facts = ContenuRubrique::equipementsApres($siteRendu->facts ?? [], $candidat);
            }
        }

        $presentation = $presenter->handle($siteRendu, $choix);
        $rubriquesOuvertes = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])
            ->when($mandat, fn ($q) => $q->pourEcole())
            ->orderByDesc('urgent')->latest()->get();
        $formationsSuivies = ProgramProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))->latest()->get();
        $horairesSuivis = PageProposal::query()->where('campus_id', $site->id)->ouvertes()->latest()->get();
        $accordsSuivis = PublicationAgreement::query()->where('campus_id', $site->id)
            ->whereIn('status', [...PublicationAgreement::EN_ATTENTE, 'diffuse', 'echec'])->whereNull('closed_at')->latest()->get();

        $suivisUnifies = $this->unifierSuivis($site, DesaccordOuvert::sur($site), $mandat, $rubriquesOuvertes, $formationsSuivies, $horairesSuivis, $accordsSuivis);

        $estPubliee = $site->publication === Publication::Publiee && $site->public_number !== null;

        // Dans l'espace école, une formation choisie s'ouvre dans l'aperçu : l'adresse publique n'existe pas sur cet hôte.
        return view($estPubliee ? 'ecole.apercu-famille' : 'ecole.apercu-brouillon', ['racine' => rtrim(route('accueil'), '/'), 'cheminPage' => $request->url()] + $presentation + [
            'mandat' => $mandat,
            'candidat' => $candidat,
            'enAttente' => $rubriquesOuvertes,
            'suivisUnifies' => $suivisUnifies,
            'retourMaPage' => AdressesEcole::maPage($site, $mandat),
            'estPubliee' => $estPubliee,
        ]);
    }

    /** Plusieurs lieux à tenir : la personne choisit le sien, le site ne le devine pas. */
    public function lieuxDeMaPage(Request $request): View|RedirectResponse
    {
        [$site, $mandat] = $this->resoudre($request);
        $lieux = $this->lieux($request->user(), $mandat);

        return $lieux->count() > 1 ? view('ecole.lieux', compact('mandat', 'lieux')) : redirect()->to(AdressesEcole::maPage($site, $mandat));
    }

    /** @return Modeles<int, Campus> Les pages actives que cette fonction peut changer. */
    private function lieux(User $acteur, SchoolMembership $mandat): Modeles
    {
        return Campus::query()->active()->whereNotNull('public_number')->visiblesPar($acteur, $mandat, PermissionEcole::ProposerSite)->avecVignette()->orderBy('public_number')->get();
    }

    /**
     * Ce que cette personne peut ouvrir ; sinon, qui peut le faire. L'administration ne lit que ce qui la concerne.
     *
     * @param  array<string, bool>  $peutRepondre
     * @return array<string, array{url:?string, qui:?string, desactivee?:bool}>
     */
    private function gestes(User $acteur, Campus $site, ?SchoolMembership $mandat, bool $estPubliee, array $peutRepondre, bool $peutCommun): array
    {
        $garder = fn (string $adresse): string => $mandat ? $adresse : Place::garder($adresse);
        $estIntervention = $mandat !== null && $mandat->estIntervention();
        $gestes = [];
        foreach (array_keys(CampusSectionProposal::RUBRIQUES) as $cle) {
            $active = $site->optionActive($cle);
            if ($mandat !== null && ! $estIntervention && ! $active) {
                $gestes[$cle] = ['url' => null, 'qui' => 'Rubrique désactivée par l’administration NTanova.', 'desactivee' => true];
            } else {
                $gestes[$cle] = ['url' => $garder(AdressesEcole::rubrique($site, $cle, $mandat)), 'qui' => null, 'desactivee' => ! $active];
            }
        }
        $formationsActives = $site->optionActive('formations');
        $gestes['formations'] = ($mandat !== null && ! $estIntervention && ! $formationsActives)
            ? ['url' => null, 'qui' => 'Rubrique désactivée par l’administration NTanova.', 'desactivee' => true]
            : ['url' => $garder(AdressesEcole::formations($site, $mandat)), 'qui' => null, 'desactivee' => ! $formationsActives];

        if (! $peutCommun && ! $gestes['mot_direction']['desactivee']) {
            // L'écran de la rubrique dit qui peut l'écrire, et comment lui donner son texte.
            $gestes['mot_direction'] = ['url' => $gestes['mot_direction']['url'].'#qui-ecrit', 'qui' => $site->aUneDirection() ? self::DIRECTION : self::SANS_DIRECTION, 'desactivee' => false];
        }
        if ($mandat === null && blank($site->statement_body) && ! $this->representation->aUnCompte($site)) {
            unset($gestes['mot_direction']);
        }
        foreach (RubriquePublique::cases() as $section) {
            $active = $site->optionActive($section->value);
            if ($mandat !== null) {
                if (! $estIntervention && ! $active) {
                    $gestes[$section->value] = ['url' => null, 'qui' => 'Rubrique désactivée par l’administration NTanova.', 'desactivee' => true];
                } else {
                    $gestes[$section->value] = $peutRepondre[$section->value]
                        ? ['url' => AdressesEcole::accords($site, $section, $mandat), 'qui' => null, 'desactivee' => ! $active]
                        : ['url' => null, 'qui' => 'C’est la direction qui s’en occupe.', 'desactivee' => ! $active];
                }
            } elseif ($estPubliee && $acteur->peutEnInterne('publier')) {
                $gestes[$section->value] = ['url' => Place::garder(route('admin.accords.site', [$site, $section])), 'qui' => null, 'desactivee' => ! $active];
            }
        }

        return $gestes;
    }

    /**
     * Une phrase : les familles lisent-elles déjà tout ce que l'école a demandé ? Aucun délai, aucune heure de contrôle.
     *
     * @param  Collection<int, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement>  $enCours
     * @param  Collection<int, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement>  $publiees
     * @return array{ton:string, titre:string, phrase:string}
     */
    private function etatDeLaPage(Collection $enCours, Collection $publiees, bool $desaccord, bool $direct = false): array
    {
        // Un retrait urgent est déjà fait pour les familles : il ne compte pas parmi ce qu'elles attendent.
        [$urgents, $enCours] = $enCours->partition(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $item instanceof CampusSectionProposal && $item->urgent && $item->status !== 'precision');
        [$chezEcole, $chezNtanova] = $enCours->partition('status', 'precision');
        $un = $enCours->count() === 1;
        $sans = 'Les familles lisent encore la page sans '.($un ? 'ce changement' : 'ces changements').'.';
        if ($desaccord && $enCours->contains(DesaccordOuvert::gardePourEcole(...))) {
            $sans = DesaccordOuvert::POUR_ECOLE.' '.$sans;
        }
        $arrivent = $publiees->filter(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $item->attendControle());

        return match (true) {
            $enCours->isNotEmpty() => ['ton' => 'attente', 'phrase' => $sans, 'titre' => implode(', ', array_filter([
                $chezNtanova->isEmpty() ? null : Enseignement::nombre($chezNtanova->count(), 'changement attend NTanova', 'changements attendent NTanova'),
                $chezEcole->isEmpty() ? null : Enseignement::nombre($chezEcole->count(), 'demande attend votre réponse', 'demandes attendent votre réponse'),
            ]))],
            $arrivent->contains(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $item->check_attempts > 0) => ['ton' => 'attente', 'titre' => 'Un changement publié n’est pas encore visible', 'phrase' => 'Les familles lisent peut-être encore l’ancienne version. Regardez la rubrique concernée plus bas.'],
            $arrivent->isNotEmpty() => ['ton' => 'publie', 'titre' => 'Vos changements sont publiés', 'phrase' => 'Votre page se met à jour.'],
            $urgents->isNotEmpty() => ['ton' => 'attente', 'titre' => 'NTanova vérifie votre retrait urgent', 'phrase' => 'Les familles ne voient déjà plus ce que vous avez retiré. Le reste de la page est à jour.'],
            $direct => ['ton' => 'publie', 'titre' => 'Votre page publique est en ligne', 'phrase' => 'Chaque modification enregistrée ici est publiée immédiatement pour les familles.'],
            default => ['ton' => 'publie', 'titre' => 'Votre page est à jour', 'phrase' => 'Les familles lisent ce qui est écrit ici.'],
        };
    }

    /**
     * @param  array{rubrique:string, le:Carbon, motif:string, url:?string, item:CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement}  $dernier
     * @return array<string, mixed>
     */
    private function ligneDeRefus(array $dernier, Campus $site): array
    {
        $item = $dernier['item'];

        return [
            'circuit' => 'refus',
            'titre' => match (true) {
                $item instanceof CampusSectionProposal => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
                $item instanceof ProgramProposal => 'Formations et groupes',
                $item instanceof PageProposal => 'Horaires',
                default => $item->section->titre(),
            },
            'resume' => match (true) {
                $item instanceof CampusSectionProposal => ContenuRubrique::detail($item),
                $item instanceof ProgramProposal => ElementFormation::resume($item),
                $item instanceof PageProposal => PageProposal::libelle($item->shifts),
                default => implode(' · ', array_map($item->section->affichage(...), $item->lignes())),
            },
            'etat' => $item->etat(true),
            'pastille' => 'pastille-urgent',
            'urgent' => false,
            'url' => $dernier['url'],
            'geste' => 'Revoir ma demande',
            'apercu_url' => null,
            'motif' => $dernier['motif'],
            'revient' => app(RefusRecus::class)->revient($item, $site),
            'date' => 'Réponse du '.Enseignement::date($dernier['le']),
        ];
    }

    public function historique(Request $request): View
    {
        [$site, $mandat] = $this->resoudre($request);

        $rubriques = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->pourEcole())
            ->latest('updated_at')->limit(30)->get();
        $formations = ProgramProposal::query()->with('formation')->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))
            ->latest('updated_at')->limit(30)->get();
        $horaires = PageProposal::query()->where('campus_id', $site->id)
            ->latest('updated_at')->limit(30)->get();
        $accords = PublicationAgreement::query()->where('campus_id', $site->id)
            ->latest('updated_at')->limit(30)->get();

        return view('ecole.historique-page', [
            'site' => $site,
            'mandat' => $mandat,
            'rubriques' => $rubriques,
            'formations' => $formations,
            'horaires' => $horaires,
            'accords' => $accords,
            // Un prix ou un numéro se lit ici avec le droit qui ouvre son écran d'accord ; les autres lisent le geste et sa date.
            'lisibles' => array_values(array_filter(RubriquePublique::cases(), fn (RubriquePublique $rubrique): bool => $mandat === null
                || Campus::query()->visiblesPar($request->user(), $mandat, $rubrique->permission())->whereKey($site->id)->exists())),
            // Ce que NTanova a retiré avant que l'école ait un compte reste chez NTanova.
            'retraits' => array_filter(RetirerAncienneValeur::duSite($site), fn (array $retrait): bool => $retrait['ecole']),
            'retourMaPage' => AdressesEcole::maPage($site, $mandat),
        ]);
    }

    public function retraitUrgent(Request $request): RedirectResponse
    {
        [$site, $mandat] = $this->resoudre($request);
        $retour = AdressesEcole::maPage($site, $mandat);

        $champs = $request->validate([
            'rubrique' => 'required|in:photos,telephone',
            'cible' => 'required|string|max:120',
            'motif' => 'required|string|min:3|max:500',
        ], $request->input('rubrique') === 'photos' ? ['cible.required' => 'Choisissez la photo à retirer.'] : []);

        try {
            $this->proposer->retirerEnUrgence(
                $request->user(),
                $site->id,
                $champs['rubrique'],
                $champs['cible'],
                $champs['motif'],
                $mandat?->id,
            );
        } catch (ValidationException $erreur) {
            return redirect($retour.'#titre-retrait-urgent')->withErrors($erreur->validator)->withInput($request->only(['rubrique', 'cible', 'motif']));
        }

        // Pas de message qui passe : « Ma page » dit ce qui est masqué, maintenant et à chaque retour.
        return redirect($retour);
    }

    /**
     * Les retraits urgents qui masquent en ce moment une photo ou un numéro de ce site.
     *
     * @return Collection<int, CampusSectionProposal>
     */
    private function retraitsUrgents(Campus $site): Collection
    {
        // Un numéro redonné depuis met fin au retrait : la page le montre.
        $numeros = $this->enseigne->retraits($site)->pluck('id');

        return CampusSectionProposal::query()->aSuivre()->where('urgent', true)
            ->where('institution_id', $site->institution_id)->whereIn('section', ['photos', 'telephone', 'mot_direction'])
            ->oldest()->get()->toBase()
            ->filter(fn (CampusSectionProposal $retrait): bool => $retrait->section !== 'telephone' || $numeros->contains($retrait->id))
            // Le logo et le mot sont communs à tous les sites de l'établissement, le reste ne touche que ce site.
            ->filter(fn (CampusSectionProposal $retrait): bool => $retrait->campus_id === $site->id || $retrait->section === 'mot_direction'
                || ($retrait->section === 'photos' && ($retrait->payload['kind'] ?? null) === 'logo'));
    }

    /**
     * Ce qui est vrai maintenant sur la page publique, avec l'heure de Brazzaville.
     *
     * @param  Collection<int, CampusSectionProposal>  $retraits
     * @return list<string>
     */
    private function ditCeQuiEstMasque(Campus $site, Collection $retraits, bool $aLEcole, bool $estPubliee): array
    {
        if ($retraits->isEmpty()) {
            return [];
        }
        $leNumero = $aLEcole ? 'votre numéro' : 'le numéro de l’école';
        $phrases = $retraits->map(function (CampusSectionProposal $retrait) use ($site, $leNumero): string {
            $le = $retrait->created_at->copy()->timezone('Africa/Brazzaville');
            $heure = $le->format("G\u{A0}\\h\u{A0}i");
            $depuis = $le->isSameDay(now('Africa/Brazzaville')) ? $heure : 'le '.Enseignement::date($le->toDateString()).' à '.$heure;
            if ($retrait->section === 'mot_direction') {
                return 'Le mot de la direction n’est plus visible depuis '.$depuis.'.';
            }
            if ($retrait->section !== 'telephone') {
                return (($retrait->payload['kind'] ?? null) === 'logo' ? 'Le logo retiré' : 'La photo retirée').' n’est plus visible depuis '.$depuis.'.';
            }
            $restes = ContenuRubrique::textesAvecNumero($site, (string) $retrait->target_key);

            return $restes === []
                ? Str::ucfirst($leNumero).' n’est plus visible depuis '.$depuis.'.'
                : 'Depuis '.$depuis.', '.$leNumero.' ne sert plus à vous appeler, mais il reste écrit dans : '.implode(', ', $restes).'.';
        });
        // Un autre numéro, celui de l'enseigne par exemple, peut rester sur la page.
        if ($estPubliee && $retraits->contains('section', 'telephone') && ($autre = app(PresenterSite::class)->handle($site, [])['telephone'])) {
            $phrases->push('Un autre numéro reste affiché : '.str_replace(' ', "\u{A0}", TelephoneCongo::lisible($autre)).'.');
        }

        return $phrases->unique()->values()->all();
    }

    /**
     * @param  Collection<int, CampusSectionProposal>  $rubriques
     * @param  Collection<int, ProgramProposal>  $formations
     * @param  Collection<int, PageProposal>  $horaires
     * @param  Collection<int, PublicationAgreement>  $accords
     * @return list<array{circuit:string,titre:string,resume:string,etat:string,urgent:bool,url:string,apercu_url:?string}>
     */
    private function unifierSuivis(
        Campus $site,
        bool $desaccord,
        ?SchoolMembership $mandat,
        Collection $rubriques,
        Collection $formations,
        Collection $horaires,
        Collection $accords,
    ): array {
        $lignes = [];
        $etat = fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): string => $mandat ? DesaccordOuvert::etatPourEcole($item, $desaccord) : DesaccordOuvert::etatPourNtanova($item, $desaccord);
        $suivi = fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, bool $deLEcole): array => [
            'geste' => $mandat !== null && $item->status === 'precision' ? 'Répondre à NTanova' : 'Ouvrir le suivi',
            'date' => match (true) {
                $item->published_at !== null => 'Publiée le '.Enseignement::date($item->published_at),
                // « Envoyée à NTanova » se lit juste avant.
                $deLEcole => ($mandat !== null && $item->status === 'envoyee' ? 'le ' : 'Envoyée le ').Enseignement::date($item instanceof ProgramProposal ? $item->proposed_at : $item->created_at),
                default => 'Préparée par NTanova le '.Enseignement::date($item->created_at),
            },
            'motif' => $mandat !== null && $item->status === 'precision' && ! $item instanceof PublicationAgreement ? (string) (collect($item->dialogue)->where('geste', 'preciser')->last()['texte'] ?? '') : null,
        ];
        foreach ($rubriques as $item) {
            $url = array_key_exists($item->section, CampusSectionProposal::RUBRIQUES)
                ? AdressesEcole::rubrique($site, $item->section, $mandat).'#demande-'.$item->id
                : AdressesEcole::maPage($site, $mandat);
            $lignes[] = [
                'circuit' => 'rubrique',
                'titre' => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
                'resume' => ContenuRubrique::detail($item),
                'etat' => $etat($item),
                'pastille' => $item->pastille($mandat !== null),
                'urgent' => $item->urgent,
                'url' => $url,
                'apercu_url' => $item->operation === 'enregistrer' && $site->publication === Publication::Publiee
                    ? AdressesEcole::avec(AdressesEcole::apercuFamille($site, $mandat), ['proposition' => $item->id])
                    : null,
            ] + $suivi($item, $item->parEcole());
        }
        foreach ($formations as $item) {
            $lignes[] = [
                'circuit' => 'formation',
                'titre' => 'Formations et groupes',
                'resume' => ElementFormation::resume($item),
                'etat' => $etat($item),
                'pastille' => $item->pastille($mandat !== null),
                'urgent' => false,
                'url' => AdressesEcole::formations($site, $mandat).'#demande-'.$item->id,
                'apercu_url' => null,
            ] + $suivi($item, $item->parEcole());
        }
        foreach ($horaires as $item) {
            $lignes[] = [
                'circuit' => 'horaires',
                'titre' => 'Horaires',
                'resume' => PageProposal::libelle($item->shifts),
                'etat' => $etat($item),
                'pastille' => $item->pastille($mandat !== null),
                'urgent' => false,
                'url' => match (true) {
                    $mandat !== null => route('horaires.fiche', [$mandat, $site]).'#demande-'.$item->id,
                    in_array($item->status, PageProposal::EN_COURS, true) => route('admin.relecture'),
                    default => route('admin.publication.index'),
                },
                'apercu_url' => null,
            ] + $suivi($item, true);
        }
        foreach ($accords as $item) {
            $lignes[] = [
                'circuit' => 'accord',
                'titre' => $item->section->titre(),
                'resume' => implode(' · ', array_map($item->section->affichage(...), $item->lignes())),
                'etat' => $etat($item),
                'pastille' => $item->pastille($mandat !== null),
                'urgent' => false,
                'url' => match (true) {
                    $mandat !== null => AdressesEcole::accords($site, $item->section, $mandat),
                    $item->note() => route('admin.accords.site', [$site, $item->section]),
                    default => route('admin.accords'),
                },
                'apercu_url' => null,
            ] + $suivi($item, ! $item->note());
        }

        usort($lignes, fn (array $a, array $b): int => ($b['urgent'] <=> $a['urgent']));

        return $lignes;
    }

    /** @return array<string,string> */
    private function selection(Request $request): array
    {
        $choix = Arr::only($request->query(), ['formation', 'groupe', 'classe']);
        foreach ($choix as $cle => $valeur) {
            if (! is_string($valeur) || ! preg_match('/^[a-z0-9_-]{1,80}$/D', $valeur)) {
                unset($choix[$cle]);
            }
        }

        return $choix;
    }

    /** @return array{0:Campus,1:?SchoolMembership,2:bool} */
    private function resoudre(Request $request): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [$site, $mandat] = $this->resolution->pourPermission(
                $request->user(),
                $numero,
                PermissionEcole::ProposerSite,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );

            return [$site, $mandat, false];
        }

        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        [$site, $mandat] = $this->proposer->site($request->user(), (string) $request->route('site'), $mandatId);

        return [$site, $mandat, $mandat !== null];
    }
}
