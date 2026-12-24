<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\PresenterSite;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Geste;
use App\Support\Demandes\Place;
use Illuminate\Http\Request;

/**
 * Le dossier d'une école, côté travail : ce qui attend une décision ici, ce qui attend l'école, et le seul bouton utile maintenant.
 * Les demandes, leurs mots et leurs droits viennent de la liste « À traiter » : rien n'est recalculé ici.
 */
final class OuvrirDossier
{
    public const ETATS = ['brouillon' => 'Page pas encore en ligne', 'publiee' => 'Page en ligne', 'retiree' => 'Page retirée'];

    private const TONS = ['brouillon' => 'incomplet', 'publiee' => 'publie', 'retiree' => 'incomplet'];

    public function __construct(
        private DemandesATraiter $demandes,
        private OuvrirDemande $ouvrir,
        private ReponsesDesEcoles $ecoles,
        private VerifierRepresentationSite $representation,
        private PresenterSite $presenter,
        private RubriquesDuDossier $rubriques,
    ) {}

    /**
     * @param  array{demande?: ?string, suite?: ?string, page?: ?int}  $adresse
     * @return array<string, mixed>
     */
    public function handle(Campus $site, User $acteur, Request $request, array $adresse): array
    {
        $gestes = $acteur->gestesInternes();
        $origine = $this->origine($acteur, $gestes, Place::portee($request));
        $ecoles = $origine ? [] : Place::recherche($request->query(Place::ECOLES));
        $venue = Place::venue(http_build_query([Place::CHAMP => $origine?->valeurs() ?? [], Place::ECOLES => $ecoles]));

        $ici = new Place(dossier: $site->id, venue: $venue);

        $file = $this->demandes->lire($acteur, $gestes, null, (int) ($adresse['page'] ?? 1), $site);
        parse_str($venue, $enPlus);
        $lignes = $file['lignes']->appends($enPlus);
        $toutes = $lignes->getCollection();
        $trouver = fn (?string $cle) => $cle === null ? null : $toutes->firstWhere('cle', $cle) ?? $this->demandes->trouver($acteur, $gestes, $cle, $site);
        $choisie = $trouver($adresse['demande'] ?? null);
        // Celle que cette personne peut faire avancer passe devant celle qui attend quelqu'un d'autre.
        $ouverte = $choisie ?? $trouver($adresse['suite'] ?? null) ?? $trouver($origine?->demande)
            ?? $toutes->firstWhere('empechement', null) ?? $toutes->first();
        $publique = $this->presenter->handle($site, []);
        $attentes = $this->rubriques->attentes($site);
        $manques = $this->rubriques->manques($site, $publique, $gestes, $ici, $attentes);
        $place = array_filter(['page' => $lignes->currentPage() > 1 ? $lignes->currentPage() : null, 'dossier' => $site->id, 'venue' => $venue]);

        return [
            'etat' => $this->etat($site),
            'publique' => $publique,
            'groupes' => $this->rubriques->groupes($site, $publique, $gestes, $ici, $attentes),
            'manques' => $manques,
            'aUnCompte' => $this->representation->aUnCompte($site),
            'lignes' => $lignes,
            'ouverte' => $ouverte,
            'demande' => $ouverte === null ? null : $this->ouvrir->handle($ouverte, $acteur, $gestes, $place + ['suite' => $this->demandes->voisine($acteur, $gestes, null, $ouverte->cle, $site)]),
            'choisir' => fn (string $cle): string => (new Place(page: $place['page'] ?? null, demande: $cle, dossier: $site->id, venue: $venue))->ouverte().'#decision',
            // Une décision vient de le dire, ou une erreur : pas une phrase de plus.
            'dejaTraitee' => isset($adresse['demande']) && $choisie === null && ! $request->session()->has('errors') && ! $request->session()->has('status'),
            'ensuite' => $ouverte === null ? $this->ensuite($site, $gestes, $ici, $manques) : null,
            'chezEcole' => $this->ecoles->pourSite($site, in_array('publier', $gestes, true)),
            'ici' => $ici,
            'comptes' => SchoolMembership::query()->enCours()->covering($site)->with('user:id,name')->oldest()->get(),
            'invitations' => SchoolInvitation::query()->encoreOffertes()->where('institution_id', $site->institution_id)
                ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))->get(['id', 'role', 'expires_at']),
            'gestes' => $gestes,
            'retour' => $origine
                ? ['adresse' => $origine->ligne(), 'libelle' => $origine->libelle()]
                : ['adresse' => route('admin.catalogue.index', $ecoles), 'libelle' => 'Écoles'],
        ];
    }

    /**
     * La ligne d'où vient la personne. Une fois décidée, celle d'après prend sa place : le retour tombe toujours au bon endroit.
     *
     * @param  list<string>  $gestes
     */
    private function origine(User $acteur, array $gestes, ?Place $origine): ?Place
    {
        if ($origine?->demande === null || $this->demandes->trouver($acteur, $gestes, $origine->demande)) {
            return $origine;
        }
        if ($origine->suite && $this->demandes->trouver($acteur, $gestes, $origine->suite)) {
            return $origine->pour($origine->suite, $this->demandes->voisine($acteur, $gestes, $origine->filtre, $origine->suite));
        }

        return $origine;
    }

    /** @return array{familles: string, libelle: string, ton: string, enLigne: bool} */
    private function etat(Campus $site): array
    {
        $etat = $this->enLigne($site) || $site->publication !== Publication::Publiee ? $site->publication->value : Publication::Brouillon->value;

        return ['familles' => match ($etat) {
            'publiee' => 'Ce que voient les familles', 'retiree' => 'Ce que contenait la page', default => 'Ce que verront les familles'
        }, 'libelle' => self::ETATS[$etat], 'ton' => self::TONS[$etat], 'enLigne' => $this->enLigne($site)];
    }

    private function enLigne(Campus $site): bool
    {
        return $site->publication === Publication::Publiee && $site->public_number !== null;
    }

    /**
     * Rien n'attend de décision : ce qu'on peut faire de mieux pour cette page, ou qui doit agir avant.
     *
     * @param  list<string>  $gestes
     * @param  array<string, array{bouton: string, adresse: ?string}>  $manques
     * @return array{phrase: ?string, geste: ?Geste, attend: ?string}
     */
    private function ensuite(Campus $site, array $gestes, Place $ici, array $manques): array
    {
        $dire = fn (?string $phrase, ?Geste $geste = null, ?string $attend = null): array => compact('phrase', 'geste', 'attend');
        $relire = in_array('relire', $gestes, true);
        $vers = fn (string $libelle, string $route): Geste => new Geste($libelle, $ici->sur(route($route, $site)), lien: true);

        if ($site->publication === Publication::Retiree) {
            return in_array('publier', $gestes, true)
                ? $dire('Cette page est retirée : les familles ne voient plus cette école. Pour la reprendre en brouillon, ouvre « Gestes rares », plus bas.')
                : $dire('Cette page est retirée : les familles ne voient plus cette école.', null, 'Une autre personne doit la reprendre en brouillon.');
        }
        if ($site->private_status !== 'ouvert') {
            return $dire('L’espace de cette école est fermé pour l’instant : rien ne se prépare ici.');
        }
        if ($this->representation->ecoleConfirme($site)) {
            return $relire ? $dire('Si tu prépares une correction, l’école la confirme avant toute publication.', $vers('Préparer une correction', 'admin.rubriques.ma-page'))
                : $dire(null, null, 'Une autre personne doit préparer la correction.');
        }
        if ($motif = $this->representation->motifBlocage($site)) {
            return $dire(null, null, $motif);
        }
        if (! $relire) {
            return $dire(null, null, 'Une autre personne doit compléter cette page.');
        }
        if (! $this->enLigne($site)) {
            return $dire('Les familles ne voient pas encore cette école.', $vers('Préparer la première publication', 'admin.catalogue.publier.voir'));
        }

        // Le premier manque que cette personne peut combler ; une page complète se corrige.
        $premier = array_find($manques, fn (array $manque): bool => $manque['adresse'] !== null);
        $geste = $premier ? new Geste($premier['bouton'], (string) $premier['adresse'], lien: true) : $vers('Préparer une correction', 'admin.rubriques.ma-page');

        return in_array('publier_sans_compte', $gestes, true)
            ? $dire('Cette école n’a pas de compte : tu complètes toi-même, en notant d’où vient le renseignement.', $geste)
            : $dire('Cette école n’a pas de compte. Tu prépares, une autre personne décide.', $geste);
    }
}
