<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ElementFormation;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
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
use App\Support\AdressesEcole;
use App\Support\Demandes\Place;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Illuminate\Contracts\View\View;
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
    public function __construct(
        private ProposerRubrique $proposer,
        private ResoudreMandatSite $resolution,
        private PageProposeeController $proposee,
        private VerifierRepresentationSite $representation = new VerifierRepresentationSite,
    ) {}

    public function hub(Request $request): View|RedirectResponse|Response
    {
        $acteur = $request->user();
        if ($avantLaMiseEnLigne = $this->proposee->voir($request)) {
            return $avantLaMiseEnLigne;
        }
        [$site, $mandat, $ancienneUrl] = $this->resoudre($request);
        if ($ancienneUrl && $mandat !== null && $site->public_number) {
            return redirect()->to(AdressesEcole::maPage($site, $mandat));
        }
        $site->loadMissing([
            'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'),
            'programs' => fn ($q) => $q->actifs()->orderBy('title'),
            'fees' => fn ($q) => $q->actifs(),
            'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
            'institution.media' => fn ($q) => $q->actifs()->orderBy('id'),
        ]);

        $rubriquesOuvertes = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])
            ->when($mandat, fn ($q) => $q->pourEcole())
            ->orderByDesc('urgent')->latest()->get();
        $enCours = $rubriquesOuvertes->whereIn('status', CampusSectionProposal::EN_COURS)->groupBy('section');
        // Ce qui est en ligne se dit pareil, que l'école ou NTanova l'ait demandé.
        $rubriquesPubliees = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...CampusSectionProposal::A_VERIFIER, 'constatee'])->get()->toBase()->groupBy('section');

        $formationsSuivies = ProgramProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))
            ->latest()->get();
        $formationsEnCours = $formationsSuivies->whereNotIn('status', ProgramProposal::A_VERIFIER)->count();
        $formationsPubliees = ProgramProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...ProgramProposal::A_VERIFIER, 'constatee'])->get();

        $horairesSuivis = PageProposal::query()->where('campus_id', $site->id)->ouvertes()->latest()->get();
        $horairesEnCours = $horairesSuivis->whereIn('status', PageProposal::EN_COURS)->count();
        $horairesPublies = PageProposal::query()->where('campus_id', $site->id)
            ->whereIn('status', [...PageProposal::A_VERIFIER, 'constatee'])->get();

        // Un accord noté par NTanova attend l'école dès qu'elle a un compte : il n'est plus à vérifier chez NTanova.
        $accordsNotes = PublicationAgreement::query()->where('campus_id', $site->id)->aConfirmer()->latest()->get()
            ->filter(fn (PublicationAgreement $a): bool => $a->attendEcole())->values();
        $accordsEnCours = PublicationAgreement::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereKeyNot($accordsNotes->modelKeys()))
            ->whereIn('status', PublicationAgreement::EN_ATTENTE)->latest()->get()
            ->groupBy(fn (PublicationAgreement $a): string => $a->section->value);
        $accordsAVerifier = PublicationAgreement::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereKeyNot($accordsNotes->modelKeys()))
            ->whereIn('status', ['diffuse', 'echec'])->whereNull('closed_at')->latest()->get()
            ->groupBy(fn (PublicationAgreement $a): string => $a->section->value);
        $accordsActifs = PublicationAgreement::query()->where('campus_id', $site->id)
            ->affiches()->get()->groupBy(fn (PublicationAgreement $a): string => $a->section->value);

        $estPubliee = $site->publication === Publication::Publiee && $site->public_number !== null;
        $retraitsUrgents = $this->retraitsUrgents($site);
        $peutCommun = $mandat === null
            || Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerCommun)->whereKey($site->id)->exists();
        $peutTelephone = $mandat !== null
            && Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::AutoriserTelephone)->whereKey($site->id)->exists();
        $peutFrais = $mandat !== null
            && Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::AutoriserFrais)->whereKey($site->id)->exists();

        // Sans mandat, c'est NTanova : la carte ouvre l'écran où un accord reçu se note, se publie et se retire.
        $peutNoter = $mandat === null && $estPubliee && $acteur->peutEnInterne('publier');
        $lienAccord = fn (RubriquePublique $section): string => $mandat ? AdressesEcole::accords($site, $section, $mandat) : Place::garder(route('admin.accords.site', [$site, $section]));

        $lienRubrique = fn (string $cle): string => $mandat ? AdressesEcole::rubrique($site, $cle, $mandat) : Place::garder(AdressesEcole::rubrique($site, $cle, null));
        $lienFormations = $mandat ? AdressesEcole::formations($site, $mandat) : Place::garder(AdressesEcole::formations($site, null));

        // Une demande publiée dit elle-même si les familles la voient ; celle qui coince passe devant.
        /** @param iterable<int, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement> $publiees */
        $statut = function (bool $rempli, int $attente, iterable $publiees = []) use ($estPubliee, $mandat): array {
            if ($attente > 0) {
                return ['classe' => 'pastille-attente', 'libelle' => Enseignement::nombre($attente, 'demande en cours', 'demandes en cours')];
            }
            // Un retrait constaté ne décrit pas ce qui reste en ligne dans la rubrique.
            $derniere = collect($publiees)->reject(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $item->estRetrait() && $item->estEnLigne())->sortByDesc(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): array => [
                $item->attendControle(), $item->check_attempts, $item->observed_at?->getTimestamp(),
            ])->first();
            if ($derniere && ($rempli || $derniere->attendControle())) {
                return ['classe' => $derniere->pastille(), 'libelle' => $derniere->etat($mandat !== null)];
            }
            if (! $rempli) {
                return ['classe' => 'pastille-incomplet', 'libelle' => 'À compléter'];
            }

            return $estPubliee
                ? ['classe' => 'pastille-publie', 'libelle' => 'En ligne']
                : ['classe' => 'pastille-incomplet', 'libelle' => 'Brouillon (non publié)'];
        };

        $ecole = $site->institution;
        $logo = $ecole->media->firstWhere('kind', 'logo');
        $nbPhotos = $site->media->count() + ($logo ? 1 : 0);
        $cycles = $site->cycles->pluck('cycle')->map(fn (string $c): string => Enseignement::CYCLES[$c] ?? $c)->all();
        $telActif = $accordsActifs->has('telephone') || (filled($site->public_phone) && $site->public_phone_agreed_on !== null);
        $fraisActif = $accordsActifs->has('frais') || $site->fees->isNotEmpty();
        $places = $site->show_openings_public ? count($site->openings ?? []) : 0;
        $effectifs = $site->show_class_sizes_public ? count($site->class_sizes ?? []) : 0;

        $groupes = [
            'Identité et lieu' => [
                [
                    'cle' => 'identite',
                    'titre' => 'Identité et liens',
                    'resume' => implode(' · ', array_filter([$ecole->name, $site->label, $ecole->website_url ? 'Site web' : null])),
                    'url' => $lienRubrique('identite'),
                    'statut' => $statut(filled($ecole->name), $enCours->get('identite')?->count() ?? 0, $rubriquesPubliees->get('identite') ?? []),
                ],
                [
                    'cle' => 'localisation',
                    'titre' => 'Localisation et repère',
                    'resume' => implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood, $site->landmark ? 'Repère renseigné' : null])) ?: 'À préciser',
                    'url' => $lienRubrique('localisation'),
                    'statut' => $statut(filled($site->city) && (filled($site->landmark) || $site->latitude !== null), $enCours->get('localisation')?->count() ?? 0, $rubriquesPubliees->get('localisation') ?? []),
                ],
                [
                    'cle' => 'photos',
                    'titre' => 'Photos et logo',
                    'resume' => $nbPhotos ? Enseignement::nombre($nbPhotos, 'image active', 'images actives') : 'Aucune photo publiée',
                    'url' => $lienRubrique('photos'),
                    'statut' => $statut($nbPhotos > 0, $enCours->get('photos')?->count() ?? 0, $rubriquesPubliees->get('photos') ?? []),
                ],
            ],
            'Offre et pédagogie' => [
                [
                    'cle' => 'enseignement',
                    'titre' => 'Cycles, langues et horaires',
                    'resume' => $cycles !== [] ? implode(', ', $cycles) : 'Aucun cycle renseigné',
                    'url' => $lienRubrique('enseignement'),
                    'statut' => $statut($cycles !== [], ($enCours->get('enseignement')?->count() ?? 0) + $horairesEnCours, $horairesPublies->toBase()->concat($rubriquesPubliees->get('enseignement') ?? [])),
                ],
                [
                    'cle' => 'formations',
                    'titre' => 'Formations et groupes de cours',
                    'resume' => $site->programs->isNotEmpty() ? Enseignement::nombre($site->programs->count(), 'formation active', 'formations actives') : 'Aucune formation détaillée',
                    'url' => $lienFormations,
                    'statut' => $statut($site->programs->isNotEmpty(), $formationsEnCours, $formationsPubliees),
                ],
                [
                    'cle' => 'places_effectifs',
                    'titre' => 'Places et effectifs',
                    'resume' => $places + $effectifs > 0 ? Enseignement::nombre($places, 'annonce de places', 'annonces de places').' · '.Enseignement::nombre($effectifs, 'effectif', 'effectifs') : 'Non affichés publiquement',
                    'url' => $lienRubrique('places_effectifs'),
                    'statut' => $statut($places + $effectifs > 0, $enCours->get('places_effectifs')?->count() ?? 0, $rubriquesPubliees->get('places_effectifs') ?? []),
                ],
            ],
            'Inscriptions et contacts' => array_values(array_filter([
                $peutTelephone || $peutNoter ? [
                    'cle' => 'telephone',
                    'titre' => 'Téléphone public',
                    'resume' => match (true) {
                        $retraitsUrgents->contains('section', 'telephone') => 'Retrait urgent en cours',
                        $telActif => 'Numéro autorisé à la publication',
                        default => $site->signboard_phone ? 'Enseigne relevée uniquement' : 'Aucun numéro public',
                    },
                    'url' => $lienAccord(RubriquePublique::Telephone),
                    'statut' => $statut($telActif, ($accordsEnCours->get('telephone')?->count() ?? 0) + ($enCours->get('telephone')?->count() ?? 0), collect($accordsActifs->get('telephone'))->concat($rubriquesPubliees->get('telephone') ?? [])),
                ] : null,
                $peutFrais || $peutNoter ? [
                    'cle' => 'frais',
                    'titre' => 'Frais de scolarité',
                    'resume' => $fraisActif ? 'Tarifs autorisés' : 'Aucun tarif publié',
                    'url' => $lienAccord(RubriquePublique::Frais),
                    'statut' => $statut($fraisActif, $accordsEnCours->get('frais')?->count() ?? 0, $accordsActifs->get('frais') ?? []),
                ] : null,
                [
                    'cle' => 'admissions',
                    'titre' => 'Admissions et calendrier',
                    'resume' => ! empty($site->admissions) ? Enseignement::nombre(count($site->admissions), 'année renseignée', 'années renseignées') : 'Aucun dossier d’admission publié',
                    'url' => $lienRubrique('admissions'),
                    'statut' => $statut(! empty($site->admissions), $enCours->get('admissions')?->count() ?? 0, $rubriquesPubliees->get('admissions') ?? []),
                ],
            ])),
            'Confiance et vie de l’école' => [
                [
                    'cle' => 'equipements',
                    'titre' => 'Équipements sur place',
                    'resume' => ! empty($site->facts) ? Enseignement::nombre(count($site->facts), 'équipement renseigné', 'équipements renseignés') : 'Non renseigné',
                    'url' => $lienRubrique('equipements'),
                    'statut' => $statut(! empty($site->facts), $enCours->get('equipements')?->count() ?? 0, $rubriquesPubliees->get('equipements') ?? []),
                ],
                [
                    'cle' => 'agrements',
                    'titre' => 'Références administratives',
                    'resume' => ! empty($site->accreditations) ? Enseignement::nombre(count($site->accreditations), 'référence renseignée', 'références renseignées') : 'Aucune référence publiée',
                    'url' => $lienRubrique('agrements'),
                    'statut' => $statut(! empty($site->accreditations), $enCours->get('agrements')?->count() ?? 0, $rubriquesPubliees->get('agrements') ?? []),
                ],
                [
                    'cle' => 'mot_direction',
                    'titre' => 'Mot de la direction',
                    'resume' => filled($site->statement_body) ? 'Déclaré le '.Enseignement::date($site->statement_stated_on) : 'Aucun mot publié',
                    'url' => $lienRubrique('mot_direction'),
                    'statut' => $statut(filled($site->statement_body), $enCours->get('mot_direction')?->count() ?? 0, $rubriquesPubliees->get('mot_direction') ?? []),
                ],
                [
                    'cle' => 'actualites',
                    'titre' => 'Actualités',
                    'resume' => ! empty($site->posts) ? Enseignement::nombre(count($site->posts), 'actualité renseignée', 'actualités renseignées') : 'Aucune actualité publiée',
                    'url' => $lienRubrique('actualites'),
                    'statut' => $statut(! empty($site->posts), $enCours->get('actualites')?->count() ?? 0, $rubriquesPubliees->get('actualites') ?? []),
                ],
            ],
        ];

        // Un refus se lit sur sa carte, avec sa raison. Une demande encore ouverte garde la première place.
        $refus = $this->derniersRefus($site, $mandat);
        $refusees = [];
        foreach ($groupes as $titre => $cartes) {
            foreach ($cartes as $rang => $carte) {
                $dernier = $refus[$carte['cle']] ?? null;
                if ($dernier === null) {
                    continue;
                }
                $groupes[$titre][$rang] = ['refus' => $dernier, 'url' => $dernier['url'] ?? $carte['url'].'#suivi',
                    'statut' => $carte['statut']['classe'] === 'pastille-attente' ? $carte['statut'] : ['classe' => 'pastille-urgent', 'libelle' => 'Demande refusée'],
                ] + $carte;
                if ($mandat) {
                    if ($dernier['item'] instanceof ProgramProposal && ($offre = $site->programs->find($dernier['item']->program_id))) {
                        $dernier['item']->setRelation('formation', $offre);
                    }
                    $refusees[] = [
                        'circuit' => 'refus',
                        'titre' => $carte['titre'],
                        'resume' => match (true) {
                            $dernier['item'] instanceof CampusSectionProposal => ContenuRubrique::detail($dernier['item']),
                            $dernier['item'] instanceof ProgramProposal => ElementFormation::resume($dernier['item']),
                            $dernier['item'] instanceof PageProposal => PageProposal::libelle($dernier['item']->shifts),
                            default => implode(' · ', $dernier['item']->lignes()),
                        },
                        'etat' => $dernier['item']->etat(true),
                        'pastille' => 'pastille-urgent',
                        'urgent' => false,
                        'url' => $groupes[$titre][$rang]['url'],
                        'apercu_url' => null,
                        'motif' => $dernier['motif'],
                    ];
                }
            }
        }

        // L'école répond en tête de page à ce que NTanova a préparé. Ce n'est pas une demande que NTanova vérifie.
        $attendEcole = fn (CampusSectionProposal|ProgramProposal $item): bool => $item->status === 'a_confirmer';
        $aConfirmer = $rubriquesOuvertes->toBase()->concat($formationsSuivies)->filter($attendEcole)->values();
        $cartesAConfirmer = $aConfirmer->map(fn (CampusSectionProposal|ProgramProposal $item): string => $item instanceof ProgramProposal ? 'formations' : $item->section)
            ->concat($accordsNotes->map(fn (PublicationAgreement $accord): string => $accord->section->value));
        $peutRepondre = [RubriquePublique::Telephone->value => $peutTelephone, RubriquePublique::Frais->value => $peutFrais];
        foreach ($groupes as $titre => $cartes) {
            foreach ($cartes as $rang => $carte) {
                if ($cartesAConfirmer->contains($carte['cle'])) {
                    $groupes[$titre][$rang]['statut'] = ['classe' => 'pastille-attente', 'libelle' => $mandat ? 'À confirmer' : 'À confirmer par l’école'];
                }
            }
        }

        $suivisUnifies = $this->unifierSuivis($site, $mandat, $mandat ? $rubriquesOuvertes->reject($attendEcole) : $rubriquesOuvertes,
            $mandat ? $formationsSuivies->reject($attendEcole) : $formationsSuivies, $horairesSuivis,
            $accordsEnCours->flatten()->concat($accordsAVerifier->flatten()));
        // L'école lit d'abord ce qui lui est revenu ; un refus sort de la liste dès qu'elle renvoie quelque chose.
        $suivisUnifies = [...$refusees, ...$suivisUnifies];

        // Ce qu'un retrait urgent masque déjà ne se propose pas à un second retrait.
        $mediasRetirables = $site->media->concat($peutCommun && $logo ? collect([$logo]) : collect())
            ->reject(fn (CampusMedia $media): bool => $retraitsUrgents->contains('target_key', $media->id));
        $telephoneRetirable = collect([$accordsActifs->get('telephone')?->first()?->payload['numero'], $site->public_phone, $site->signboard_phone])
            ->first(fn (?string $numero): bool => filled($numero) && ! $retraitsUrgents->contains('target_key', TelephoneCongo::normaliser($numero)));

        if ($mandat === null) {
            activity('assistance_page')->causedBy($acteur)->performedOn($site)->event('ouvrir_preparation')
                ->withProperties(['publication' => $site->publication->value])
                ->log('Ouverture de la préparation de page sous identité NTanova');
        }

        return view('ecole.ma-page', [
            'site' => $site,
            'mandat' => $mandat,
            'groupes' => $groupes,
            'estPubliee' => $estPubliee,
            'peutPublierFondateur' => $mandat === null && $acteur->peutEnInterne('publier_sans_compte'),
            'blocageRepresentation' => $mandat === null ? $this->representation->blocage($site)['motif'] ?? null : null,
            'ecoleConfirme' => $mandat === null && $this->representation->ecoleConfirme($site),
            'peutConfirmer' => $mandat !== null && $mandat->role === RoleEcole::Directeur,
            'affiche' => app(ConfirmerFiche::class)->affiche($site),
            'masques' => $this->ditCeQuiEstMasque($site, $retraitsUrgents, $mandat !== null, $estPubliee),
            'mediasRetirables' => $mediasRetirables,
            'telephoneRetirable' => $telephoneRetirable,
            'propositionsEnCours' => $enCours->flatten()->sortByDesc('urgent')->values(),
            'aConfirmer' => $mandat ? $aConfirmer : collect(),
            'accordsAConfirmer' => $accordsNotes->filter(fn (PublicationAgreement $accord): bool => $peutRepondre[$accord->section->value])->values(),
            'suivisUnifies' => $suivisUnifies,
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

        $suivisUnifies = $this->unifierSuivis($site, $mandat, $rubriquesOuvertes, $formationsSuivies, $horairesSuivis, $accordsSuivis);

        // Dans l'espace école, une formation choisie s'ouvre dans l'aperçu : l'adresse publique n'existe pas sur cet hôte.
        return view('ecole.apercu-famille', ['cheminPage' => $request->url()] + $presentation + [
            'mandat' => $mandat,
            'candidat' => $candidat,
            'enAttente' => $rubriquesOuvertes,
            'suivisUnifies' => $suivisUnifies,
            'retourMaPage' => AdressesEcole::maPage($site, $mandat),
            'estPubliee' => $site->publication === Publication::Publiee && $site->public_number !== null,
        ]);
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
        ]);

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
            return redirect($retour)->withErrors($erreur->validator);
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
        return CampusSectionProposal::query()->aSuivre()->where('urgent', true)
            ->where('institution_id', $site->institution_id)->whereIn('section', ['photos', 'telephone'])
            ->oldest()->get()->toBase()
            // Le logo est commun à tous les sites de l'établissement, le reste ne touche que ce site.
            ->filter(fn (CampusSectionProposal $retrait): bool => $retrait->campus_id === $site->id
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
            if ($retrait->section !== 'telephone') {
                return (($retrait->payload['kind'] ?? null) === 'logo' ? 'Le logo retiré' : 'La photo retirée').' n’est plus visible depuis '.$depuis.'.';
            }
            $restes = array_keys(array_filter([
                'le repère' => $site->landmark, 'la présentation des cours' => $site->curriculum_note, 'le mot de la direction' => $site->statement_body,
            ], fn (?string $texte): bool => TelephoneCongo::detecterDansTexte($texte, (string) $retrait->target_key)));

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
     * Le dernier refus de chaque carte, tant qu'aucune demande n'a été envoyée ou publiée depuis.
     *
     * @return array<string, array{le:Carbon, motif:string, url:?string, item:CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement}>
     */
    private function derniersRefus(Campus $site, ?SchoolMembership $mandat): array
    {
        $refus = $depuis = [];
        $noter = function (string $cle, ?Carbon $refuse, string $motif, array $suites, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, ?string $url = null) use (&$refus, &$depuis): void {
            $depuis[$cle] = max($depuis[$cle] ?? null, ...$suites);
            if ($refuse && (! isset($refus[$cle]) || $refuse->gt($refus[$cle]['le']))) {
                $refus[$cle] = ['le' => $refuse, 'motif' => $motif, 'url' => $url, 'item' => $item];
            }
        };
        $raison = fn (?array $dialogue): string => (string) (collect($dialogue)->where('geste', 'refuser')->last()['texte'] ?? '');

        // L'école ne lit que le refus de ses propres demandes, mais ce que NTanova a publié depuis le remplace aussi.
        foreach (CampusSectionProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter($item->section, $lisible && $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue),
                [$lisible ? $item->created_at : null, $item->published_at], $item);
        }
        foreach (ProgramProposal::query()->where('campus_id', $site->id)->whereNotNull('proposed_at')->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter('formations', $lisible && $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue),
                [$lisible ? $item->proposed_at : null, $item->published_at], $item);
        }
        foreach (PageProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $noter('enseignement', $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue), [$item->created_at], $item,
                $mandat ? route('horaires.fiche', [$mandat, $site]) : route('admin.publication.index'));
        }
        foreach (PublicationAgreement::query()->where('campus_id', $site->id)->get() as $item) {
            $noter($item->section->value, $item->status === 'refuse' ? $item->closed_at : null, (string) $item->answer, [$item->created_at, $item->published_at], $item);
        }

        return array_filter($refus, fn (array $dernier, string $cle): bool => ! $depuis[$cle]?->gt($dernier['le']), ARRAY_FILTER_USE_BOTH);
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
        ?SchoolMembership $mandat,
        Collection $rubriques,
        Collection $formations,
        Collection $horaires,
        Collection $accords,
    ): array {
        $lignes = [];
        foreach ($rubriques as $item) {
            $url = array_key_exists($item->section, CampusSectionProposal::RUBRIQUES)
                ? AdressesEcole::rubrique($site, $item->section, $mandat).'#suivi'
                : AdressesEcole::maPage($site, $mandat);
            $lignes[] = [
                'circuit' => 'rubrique',
                'titre' => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
                'resume' => ContenuRubrique::detail($item),
                'etat' => $item->etat($mandat !== null),
                'pastille' => $item->pastille(),
                'urgent' => $item->urgent,
                'url' => $url,
                'apercu_url' => $item->operation === 'enregistrer' && $site->publication === Publication::Publiee
                    ? AdressesEcole::apercuFamille($site, $mandat).'?proposition='.$item->id
                    : null,
            ];
        }
        foreach ($formations as $item) {
            $lignes[] = [
                'circuit' => 'formation',
                'titre' => 'Formations et groupes',
                'resume' => ElementFormation::resume($item),
                'etat' => $item->etat($mandat !== null),
                'pastille' => $item->pastille(),
                'urgent' => false,
                'url' => AdressesEcole::formations($site, $mandat),
                'apercu_url' => null,
            ];
        }
        foreach ($horaires as $item) {
            $lignes[] = [
                'circuit' => 'horaires',
                'titre' => 'Horaires',
                'resume' => PageProposal::libelle($item->shifts),
                'etat' => $item->etat($mandat !== null),
                'pastille' => $item->pastille(),
                'urgent' => false,
                'url' => match (true) {
                    $mandat !== null => route('horaires.fiche', [$mandat, $site]),
                    in_array($item->status, PageProposal::EN_COURS, true) => route('admin.relecture'),
                    default => route('admin.publication.index'),
                },
                'apercu_url' => null,
            ];
        }
        foreach ($accords as $item) {
            $lignes[] = [
                'circuit' => 'accord',
                'titre' => $item->section->titre(),
                'resume' => implode(' · ', $item->lignes()),
                'etat' => $item->etat($mandat !== null),
                'pastille' => $item->pastille(),
                'urgent' => false,
                'url' => match (true) {
                    $mandat !== null => AdressesEcole::accords($site, $item->section, $mandat),
                    $item->note() => route('admin.accords.site', [$site, $item->section]),
                    default => route('admin.accords'),
                },
                'apercu_url' => null,
            ];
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
