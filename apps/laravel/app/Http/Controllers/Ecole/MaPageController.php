<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Pages\PresenterSite;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MaPageController extends Controller
{
    public function __construct(private ProposerRubrique $proposer, private ResoudreMandatSite $resolution) {}

    public function hub(Request $request): View|RedirectResponse
    {
        $acteur = $request->user();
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

        $enCours = CampusSectionProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat, fn ($q) => $q->whereNotNull('membership_id'))
            ->get()->groupBy('section');
        $formationsEnCours = ProgramProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))
            ->count();
        $horairesEnCours = PageProposal::query()->where('campus_id', $site->id)->ouvertes()->count();
        $accordsEnCours = PublicationAgreement::query()->where('campus_id', $site->id)
            ->whereIn('status', PublicationAgreement::EN_ATTENTE)->get()->groupBy(fn (PublicationAgreement $a): string => $a->section->value);
        $accordsActifs = PublicationAgreement::query()->where('campus_id', $site->id)
            ->affiches()->get()->groupBy(fn (PublicationAgreement $a): string => $a->section->value);

        $peutCommun = $mandat === null
            || Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerCommun)->whereKey($site->id)->exists();
        $peutTelephone = $mandat !== null
            && Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::AutoriserTelephone)->whereKey($site->id)->exists();
        $peutFrais = $mandat !== null
            && Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::AutoriserFrais)->whereKey($site->id)->exists();

        $lienRubrique = fn (string $cle): string => AdressesEcole::rubrique($site, $cle, $mandat);
        $lienFormations = AdressesEcole::formations($site, $mandat);

        $statut = function (bool $rempli, int $attente): array {
            if ($attente > 0) {
                return ['classe' => 'attente', 'libelle' => $attente.' en vérification'];
            }

            return $rempli
                ? ['classe' => 'publie', 'libelle' => 'Publié']
                : ['classe' => 'incomplet', 'libelle' => 'À compléter'];
        };

        $ecole = $site->institution;
        $logo = $ecole->media->firstWhere('kind', 'logo');
        $nbPhotos = $site->media->count() + ($logo ? 1 : 0);
        $cycles = $site->cycles->pluck('cycle')->map(fn (string $c): string => Enseignement::CYCLES[$c] ?? $c)->all();
        $telActif = $accordsActifs->has('telephone') || filled($site->public_phone);
        $fraisActif = $accordsActifs->has('frais') || $site->fees->isNotEmpty();

        $groupes = [
            'Identité et lieu' => [
                [
                    'cle' => 'identite',
                    'titre' => 'Identité et liens',
                    'resume' => implode(' · ', array_filter([$ecole->name, $site->label, $ecole->website_url ? 'Site web' : null])),
                    'url' => $lienRubrique('identite'),
                    'statut' => $statut(filled($ecole->name), $enCours->get('identite')?->count() ?? 0),
                ],
                [
                    'cle' => 'localisation',
                    'titre' => 'Localisation et repère',
                    'resume' => implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood, $site->landmark ? 'Repère renseigné' : null])) ?: 'À préciser',
                    'url' => $lienRubrique('localisation'),
                    'statut' => $statut(filled($site->city) && (filled($site->landmark) || $site->latitude !== null), $enCours->get('localisation')?->count() ?? 0),
                ],
                [
                    'cle' => 'photos',
                    'titre' => 'Photos et logo',
                    'resume' => $nbPhotos ? $nbPhotos.' image(s) publiée(s)' : 'Aucune photo publiée',
                    'url' => $lienRubrique('photos'),
                    'statut' => $statut($nbPhotos > 0, $enCours->get('photos')?->count() ?? 0),
                ],
            ],
            'Offre et pédagogie' => [
                [
                    'cle' => 'enseignement',
                    'titre' => 'Cycles, langues et horaires',
                    'resume' => $cycles !== [] ? implode(', ', $cycles) : 'Aucun cycle renseigné',
                    'url' => $lienRubrique('enseignement'),
                    'statut' => $statut($cycles !== [], ($enCours->get('enseignement')?->count() ?? 0) + $horairesEnCours),
                ],
                [
                    'cle' => 'formations',
                    'titre' => 'Formations et groupes de cours',
                    'resume' => $site->programs->isNotEmpty() ? $site->programs->count().' formation(s) active(s)' : 'Aucune formation détaillée',
                    'url' => $lienFormations,
                    'statut' => $statut($site->programs->isNotEmpty(), $formationsEnCours),
                ],
                [
                    'cle' => 'places_effectifs',
                    'titre' => 'Places et effectifs',
                    'resume' => ($site->show_openings_public || $site->show_class_sizes_public)
                        ? count($site->openings ?? []).' annonce(s) de places · '.count($site->class_sizes ?? []).' effectif(s)'
                        : 'Non affichés publiquement',
                    'url' => $lienRubrique('places_effectifs'),
                    'statut' => $statut($site->show_openings_public || $site->show_class_sizes_public, $enCours->get('places_effectifs')?->count() ?? 0),
                ],
            ],
            'Inscriptions et contacts' => array_values(array_filter([
                $peutTelephone ? [
                    'cle' => 'telephone',
                    'titre' => 'Téléphone public',
                    'resume' => $telActif ? 'Numéro autorisé à la publication' : ($site->signboard_phone ? 'Enseigne relevée uniquement' : 'Aucun numéro public'),
                    'url' => AdressesEcole::accords($site, RubriquePublique::Telephone, $mandat),
                    'statut' => $statut($telActif, ($accordsEnCours->get('telephone')?->count() ?? 0) + ($enCours->get('telephone')?->count() ?? 0)),
                ] : null,
                $peutFrais ? [
                    'cle' => 'frais',
                    'titre' => 'Frais de scolarité',
                    'resume' => $fraisActif ? 'Tarifs autorisés publiés' : 'Aucun tarif publié',
                    'url' => AdressesEcole::accords($site, RubriquePublique::Frais, $mandat),
                    'statut' => $statut($fraisActif, $accordsEnCours->get('frais')?->count() ?? 0),
                ] : null,
                [
                    'cle' => 'admissions',
                    'titre' => 'Admissions et calendrier',
                    'resume' => ! empty($site->admissions) ? count($site->admissions).' année(s) renseignée(s)' : 'Aucun dossier d’admission publié',
                    'url' => $lienRubrique('admissions'),
                    'statut' => $statut(! empty($site->admissions), $enCours->get('admissions')?->count() ?? 0),
                ],
            ])),
            'Confiance et vie de l’école' => [
                [
                    'cle' => 'equipements',
                    'titre' => 'Équipements sur place',
                    'resume' => ! empty($site->facts) ? count($site->facts).' équipement(s) renseigné(s)' : 'Non renseigné',
                    'url' => $lienRubrique('equipements'),
                    'statut' => $statut(! empty($site->facts), $enCours->get('equipements')?->count() ?? 0),
                ],
                [
                    'cle' => 'agrements',
                    'titre' => 'Références administratives',
                    'resume' => ! empty($site->accreditations) ? count($site->accreditations).' référence(s) publiée(s)' : 'Aucune référence publiée',
                    'url' => $lienRubrique('agrements'),
                    'statut' => $statut(! empty($site->accreditations), $enCours->get('agrements')?->count() ?? 0),
                ],
                [
                    'cle' => 'mot_direction',
                    'titre' => 'Mot de la direction',
                    'resume' => filled($site->statement_body) ? 'Publié (déclaré le '.Enseignement::date($site->statement_stated_on).')' : 'Aucun mot publié',
                    'url' => $lienRubrique('mot_direction'),
                    'statut' => $statut(filled($site->statement_body), $enCours->get('mot_direction')?->count() ?? 0),
                ],
                [
                    'cle' => 'actualites',
                    'titre' => 'Actualités',
                    'resume' => ! empty($site->posts) ? count($site->posts).' actualité(s) publiée(s)' : 'Aucune actualité publiée',
                    'url' => $lienRubrique('actualites'),
                    'statut' => $statut(! empty($site->posts), $enCours->get('actualites')?->count() ?? 0),
                ],
            ],
        ];

        $mediasRetirables = $site->media->concat($peutCommun && $logo ? collect([$logo]) : collect());
        $telephoneRetirable = $accordsActifs->get('telephone')?->first()?->payload['numero'] ?? $site->public_phone;

        return view('ecole.ma-page', [
            'site' => $site,
            'mandat' => $mandat,
            'groupes' => $groupes,
            'peutConfirmer' => $mandat !== null && $mandat->role === RoleEcole::Directeur,
            'mediasRetirables' => $mediasRetirables,
            'telephoneRetirable' => $telephoneRetirable,
            'propositionsEnCours' => $enCours->flatten()->sortByDesc('urgent')->values(),
        ]);
    }

    public function apercu(Request $request, PresenterSite $presenter): View|RedirectResponse
    {
        [$site, $mandat, $ancienneUrl] = $this->resoudre($request);
        if ($ancienneUrl && $mandat !== null && $site->public_number) {
            return redirect()->to(AdressesEcole::apercuFamille($site, $mandat));
        }
        $presentation = $presenter->handle($site, []);
        $enAttente = CampusSectionProposal::query()->where('campus_id', $site->id)->aSuivre()
            ->when($mandat, fn ($q) => $q->whereNotNull('membership_id'))
            ->orderByDesc('urgent')->latest()->get();

        return view('ecole.apercu-famille', $presentation + [
            'mandat' => $mandat,
            'enAttente' => $enAttente,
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

        return redirect($retour)->with('status', 'Demande de retrait urgent transmise en priorité à NTanova.');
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
