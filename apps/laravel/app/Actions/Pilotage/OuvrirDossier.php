<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Geste;
use App\Support\Demandes\Place;
use App\Support\Demandes\QuiAgit;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Le dossier d'une école, côté travail : ce qui attend une décision ici, ce qui attend l'école, et le seul bouton utile maintenant.
 * Les demandes, leurs mots et leurs droits viennent de la liste « À traiter » : rien n'est recalculé ici.
 */
final class OuvrirDossier
{
    public const ETATS = ['brouillon' => 'Page pas encore en ligne', 'publiee' => 'Page en ligne', 'retiree' => 'Page retirée'];

    /** Le même état, en un mot dans une liste. */
    private const COURTS = ['brouillon' => 'Brouillon', 'publiee' => 'En ligne', 'retiree' => 'Retirée'];

    private const TONS = ['brouillon' => 'incomplet', 'publiee' => 'publie', 'retiree' => 'incomplet'];

    public function __construct(
        private DemandesATraiter $demandes,
        private OuvrirDemande $ouvrir,
        private ReponsesDesEcoles $ecoles,
        private VerifierRepresentationSite $representation,
        private PresenterSite $presenter,
        private RubriquesDuDossier $rubriques,
        private NumeroEnseigne $enseigne,
        private PublierBrouillon $brouillon,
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
        $aUnCompte = $this->representation->aUnCompte($site);
        $blocage = $this->blocage($site, $gestes, $ici);
        // Ce qui bloque se dit avant toute saisie : aucun lien vers un écran qui refuserait à la fin.
        $corriger = $blocage === null ? $gestes : [];
        $manques = $this->rubriques->manques($site, $corriger, $ici, $attentes);
        $place = array_filter(['page' => $lignes->currentPage() > 1 ? $lignes->currentPage() : null, 'dossier' => $site->id, 'venue' => $venue]);

        $chezEcole = $this->ecoles->pourSite($site, in_array('publier', $gestes, true));
        $aReprendre = array_any($chezEcole['reponses'], fn (array $r): bool => $r['suite'] !== null);
        $demande = $ouverte === null ? null : $this->ouvrir->handle($ouverte, $acteur, $gestes, $place + ['suite' => $this->demandes->voisine($acteur, $gestes, null, $ouverte->cle, $site)]);
        // Une correction qui paraîtra avec la page n'a rien d'autre à décider ici.
        $item = $demande['donnees']['item'] ?? null;

        return [
            'etat' => $this->etat($site),
            'publique' => $publique,
            // Pourquoi le numéro de l'enseigne n'est pas public, quand c'est un retrait urgent qui le cache.
            'cacheDepuis' => $this->enseigne->retraits($site)->first()?->created_at,
            'groupes' => $this->rubriques->groupes($site, $publique, $corriger, $ici, $attentes),
            'manques' => $manques,
            // La demande ouverte est parfois ce qui bloque : son bouton y mène déjà.
            'blocage' => $blocage === null ? null : ['lien' => in_array(strtok((string) $ouverte?->cle, '.'), ['gouvernance', 'representation'], true) ? null : $blocage['lien']] + $blocage,
            'lignes' => $lignes,
            'ouverte' => $ouverte,
            // Après un refus de la page, un seul bouton la prépare de nouveau : celui de la réponse de l'école.
            'demande' => $demande === null ? null : array_replace_recursive($demande, ['donnees' => ['aReprendre' => $aReprendre]]),
            'repriseSeconde' => $ouverte !== null && ! ($item instanceof CampusSectionProposal && QuiAgit::avecLaPage($item, $site)),
            'choisir' => fn (string $cle): string => (new Place(page: $place['page'] ?? null, demande: $cle, dossier: $site->id, venue: $venue))->ouverte().'#decision',
            // Une décision vient de le dire, ou une erreur : pas une phrase de plus.
            'dejaTraitee' => isset($adresse['demande']) && $choisie === null && ! $request->session()->has('errors') && ! $request->session()->has('status'),
            'ensuite' => $ouverte === null ? $this->ensuite($site, $gestes, $ici, $manques, $blocage, $aUnCompte, $aReprendre) : null,
            'chezEcole' => $chezEcole,
            'enAttente' => $file['enAttente'],
            // Ce que « Retirer la page » fermerait, dit avant le bouton.
            'fermees' => $this->enLigne($site) && in_array('publier', $gestes, true) ? ChangerPublication::fermera([$site->id])[$site->id] ?? null : null,
            'gardees' => $file['gardees'],
            'nombreGardees' => $file['nombreGardees'],
            'ici' => $ici,
            'comptes' => $comptes = SchoolMembership::query()->enCours()->covering($site)->with('user:id,name')->oldest()->get(),
            'aUnCompte' => $aUnCompte,
            'compte' => $this->compte($aUnCompte, $comptes),
            'invitations' => SchoolInvitation::query()->encoreOffertes()->where('institution_id', $site->institution_id)
                ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))->get(['id', 'role', 'expires_at']),
            'gestes' => $gestes,
            'retour' => $origine
                ? ['adresse' => $origine->ligne(), 'libelle' => $origine->libelle()]
                : ['adresse' => route('admin.catalogue.index', $ecoles).($ecoles ? '#ecole-'.$site->id : ''), 'libelle' => 'Écoles'],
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

    /**
     * Ce qui empêche de compléter cette page, et où le régler pour qui en a le droit.
     *
     * @param  list<string>  $gestes
     * @return array{nature: string, motif: string, lien: ?Geste}|null
     */
    private function blocage(Campus $site, array $gestes, Place $ici): ?array
    {
        // Page retirée ou espace fermé : c'est cela qu'il faut dire, et rien ne s'ouvre déjà. Un désaccord ferme aussi la réouverture.
        $blocage = $this->representation->blocage($site);
        if ($blocage === null || ($blocage['nature'] !== 'desaccord' && ($site->publication === Publication::Retiree || $site->private_status !== 'ouvert'))) {
            return null;
        }
        if (! in_array('acces', $gestes, true)) {
            return ['nature' => $blocage['nature'], 'motif' => $blocage['motif'].' La personne qui gère les accès doit s’en occuper.', 'lien' => null];
        }
        [$libelle, $adresse] = match ($blocage['nature']) {
            'desaccord' => ['Régler le désaccord', route('admin.gouvernance.voir', $site->institution_id)],
            'representation' => ['Voir sa demande', route('admin.representation.index')],
            'invitation' => ['Voir l’invitation', route('admin.invitations.index')],
            default => ['Voir qui dirige l’école', route('admin.gouvernance.voir', $site->institution_id)],
        };

        return ['nature' => $blocage['nature'], 'motif' => $blocage['motif'], 'lien' => new Geste($libelle, $ici->sur($adresse), lien: true)];
    }

    /**
     * Qui représente l'école, par sa fonction seulement : le nom reste dans le bloc privé.
     *
     * @param  Collection<int, SchoolMembership>  $comptes
     * @return array{phrase: string, ton: string}
     */
    private function compte(bool $aUnCompte, Collection $comptes): array
    {
        if (! $aUnCompte) {
            return ['phrase' => 'L’école n’a pas de compte', 'ton' => 'incomplet'];
        }
        $actifs = $comptes->filter(fn (SchoolMembership $m): bool => $m->etatLisible() === 'Actif')->sortBy(fn (SchoolMembership $m): int => $m->role === RoleEcole::Directeur ? 0 : 1)->unique('user_id');
        if ($premier = $actifs->first()) {
            $autres = $actifs->count() - 1;

            return ['phrase' => 'L’école a un compte · '.$premier->role->libelle().($autres ? ' et '.Enseignement::nombre($autres, 'autre', 'autres') : ''), 'ton' => 'publie'];
        }

        return ['phrase' => $comptes->isEmpty() ? 'Compte de l’école pas encore ouvert' : 'Compte de l’école suspendu', 'ton' => 'incomplet'];
    }

    /** @return array{familles: string, libelle: string, ton: string, enLigne: bool} */
    private function etat(Campus $site): array
    {
        $etat = self::cleDEtat($site);

        return ['familles' => match ($etat) {
            'publiee' => 'Ce que voient les familles', 'retiree' => 'Ce que contenait la page', default => 'Ce que verront les familles'
        }, 'libelle' => self::ETATS[$etat], 'ton' => self::TONS[$etat], 'enLigne' => $this->enLigne($site)];
    }

    /** @return array{libelle: string, ton: string} */
    public static function etatCourt(Campus $site): array
    {
        $etat = self::cleDEtat($site);

        return ['libelle' => self::COURTS[$etat], 'ton' => self::TONS[$etat]];
    }

    /** Une page publiée sans numéro n'est pas encore en ligne. */
    private static function cleDEtat(Campus $site): string
    {
        return $site->publication === Publication::Publiee && $site->public_number === null ? Publication::Brouillon->value : $site->publication->value;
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
     * @param  array{nature: string, motif: string, lien: ?Geste}|null  $blocage
     * @param  bool  $aReprendre  L'école n'a pas dit oui : sa réponse, juste dessous, porte déjà le bouton.
     * @return array{phrase: ?string, geste: ?Geste, attend: ?string, reprendre: bool}
     */
    private function ensuite(Campus $site, array $gestes, Place $ici, array $manques, ?array $blocage, bool $aUnCompte, bool $aReprendre): array
    {
        $dire = fn (?string $phrase, ?Geste $geste = null, ?string $attend = null, bool $reprendre = false): array => compact('phrase', 'geste', 'attend', 'reprendre');
        $relire = in_array('relire', $gestes, true);
        $vers = fn (string $libelle, string $route): Geste => new Geste($libelle, $ici->sur(route($route, $site)), lien: true);

        if (($blocage['nature'] ?? null) === 'desaccord') {
            $phrase = ($site->publication === Publication::Retiree ? 'Cette page est retirée. ' : '').$blocage['motif'];

            return $blocage['lien'] ? $dire($phrase, $blocage['lien']) : $dire(null, null, $phrase);
        }
        if ($site->publication === Publication::Retiree) {
            return in_array('publier', $gestes, true)
                ? $dire('Cette page est retirée : les familles ne voient plus cette école. Tu peux la reprendre en brouillon, puis la compléter'
                    .($aUnCompte ? '. Comme l’école a un compte, elle devra confirmer le retour de sa page.' : ' et la publier de nouveau.'), reprendre: true)
                : $dire('Cette page est retirée : les familles ne voient plus cette école.', null, 'Une autre personne doit la reprendre en brouillon.');
        }
        if ($site->private_status !== 'ouvert') {
            return $dire('L’espace de cette école est fermé pour l’instant : rien ne se prépare ici.');
        }
        if ($this->representation->ecoleConfirme($site)) {
            return $relire ? $dire('Si tu prépares une correction, l’école la confirme avant toute publication.', $vers('Préparer une correction', 'admin.rubriques.ma-page'))
                : $dire(null, null, 'Une autre personne doit préparer la correction.');
        }
        if ($blocage) {
            return $blocage['lien'] ? $dire($blocage['motif'], $blocage['lien']) : $dire(null, null, $blocage['motif']);
        }
        if (! $relire) {
            return $dire(null, null, 'Une autre personne doit compléter cette page.');
        }
        if (! $this->enLigne($site)) {
            // La date limite et l'état se lisent juste dessous, dans « Ce que l'école doit faire ».
            if ($aUnCompte && CampusPublicationProposal::query()->where('campus_id', $site->id)->where('status', 'a_confirmer')->exists()) {
                return $dire('C’est à l’école de répondre. Rien n’est en ligne pour l’instant.', $vers('Voir la page envoyée', 'admin.catalogue.publier.voir'));
            }

            if ($aReprendre) {
                return $dire('La page n’est pas en ligne. La réponse de l’école et la suite sont juste dessous.');
            }

            if (! $this->brouillon->diagnostiquer($site)['criteres']['info_utile']) {
                return $dire('Les familles ne voient pas encore cette école. Commence par ses niveaux, de la crèche au supérieur ; sa page se prépare ensuite.',
                    new Geste('Ajouter les niveaux', $ici->sur(route('admin.rubriques.site', [$site, 'enseignement'])), lien: true));
            }

            return $dire($aUnCompte ? 'La page n’est pas en ligne. Prépare-la, puis envoie-la à l’école : elle doit la confirmer avant qu’elle paraisse.' : 'Les familles ne voient pas encore cette école.',
                $vers('Préparer '.$site->miseEnLigne(), 'admin.catalogue.publier.voir'));
        }

        // Le premier manque que cette personne peut combler ; une page complète se corrige.
        $premier = array_find($manques, fn (array $manque): bool => $manque['adresse'] !== null);
        $geste = $premier ? new Geste($premier['bouton'], (string) $premier['adresse'], lien: true) : $vers('Préparer une correction', 'admin.rubriques.ma-page');

        return in_array('publier_sans_compte', $gestes, true)
            ? $dire('Cette école n’a pas de compte : tu complètes toi-même, en notant d’où vient le renseignement.', $geste)
            : $dire('Cette école n’a pas de compte. Tu prépares, une autre personne décide.', $geste);
    }
}
