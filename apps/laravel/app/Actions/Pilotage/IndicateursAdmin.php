<?php

namespace App\Actions\Pilotage;

use App\Enums\Publication;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RelayMission;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolReport;
use App\Models\User;

/**
 * Calcule les indicateurs de pilotage opérationnel de NTanova strictement selon les permissions
 * du compte connecté, avec les mêmes critères exacts que les files filtrées associées.
 * Aucune lecture des échanges privés des écoles n'est effectuée.
 */
final class IndicateursAdmin
{
    /**
     * @return array{
     *   calcule_a: string,
     *   blocs: list<array{
     *     cle: string,
     *     titre: string,
     *     definition: string,
     *     total: int,
     *     unite: string,
     *     lien: string,
     *     lien_libelle: string,
     *     details: list<array{libelle:string,valeur:int|string,lien:?string}>
     *   }>
     * }
     */
    public function calculer(User $acteur): array
    {
        $relecture = $acteur->peutEnInterne('relire');
        $publication = $acteur->peutEnInterne('publier');
        $decision = $acteur->peutEnInterne('decider');
        $acces = $acteur->peutEnInterne('acces');
        $assistance = $acteur->peutEnInterne('assister');
        $estAdmin = $acteur->roles()->whereIn('name', ['administrateur', 'fondateur'])->where('guard_name', 'web')->exists();

        $blocs = [];

        if ($relecture || $publication) {
            $statutsUrgenceEnCours = $relecture ? CampusSectionProposal::EN_COURS : ['acceptee'];
            $urgencesEnCours = CampusSectionProposal::query()
                ->where('urgent', true)
                ->whereIn('status', $statutsUrgenceEnCours)
                ->whereHas('campus', fn ($q) => $q->active())
                ->count();
            $urgencesAVerifier = CampusSectionProposal::query()
                ->where('urgent', true)
                ->whereIn('status', CampusSectionProposal::A_VERIFIER)
                ->whereHas('campus', fn ($q) => $q->active())
                ->count();

            $blocs[] = [
                'cle' => 'urgences',
                'titre' => 'Urgences (retraits immédiats)',
                'definition' => 'Demandes de retrait urgent actives non closes ; le masquage public est immédiat, la décision et la vérification de la page restent suivies séparément.',
                'total' => $urgencesEnCours + $urgencesAVerifier,
                'unite' => 'demande(s)',
                'lien' => route('admin.rubriques.index', ['urgent' => 1]),
                'lien_libelle' => 'Ouvrir les retraits urgents',
                'details' => [
                    ['libelle' => 'En attente de décision ou diffusion', 'valeur' => $urgencesEnCours, 'lien' => route('admin.rubriques.index', ['urgent' => 1, 'statut' => 'en_cours'])],
                    ['libelle' => 'Publiées, à vérifier sur la page', 'valeur' => $urgencesAVerifier, 'lien' => route('admin.historique', ['circuit' => 'rubriques', 'statut' => 'a_verifier', 'urgent' => 1])],
                ],
            ];
        }

        if ($decision) {
            $soumis = SchoolReport::query()->where('status', 'soumis')->count();
            $precision = SchoolReport::query()->where('status', 'precision')->count();
            $examen = SchoolReport::query()->where('status', 'examen')->count();
            $blocs[] = [
                'cle' => 'collecte',
                'titre' => 'Collecte et signalements',
                'definition' => 'Relevés relais, déclarations d’écoles et signalements non encore rattachés ou refusés, séparés par état.',
                'total' => $soumis + $precision + $examen,
                'unite' => 'dossier(s)',
                'lien' => route('admin.signalements.index'),
                'lien_libelle' => 'Ouvrir la file terrain',
                'details' => [
                    ['libelle' => 'À examiner', 'valeur' => $soumis, 'lien' => null],
                    ['libelle' => 'Précision attendue', 'valeur' => $precision, 'lien' => null],
                    ['libelle' => 'Vérification complémentaire', 'valeur' => $examen, 'lien' => null],
                ],
            ];
        }

        if ($decision) {
            $brouillons = Campus::query()->ouvert()->where('publication', Publication::Brouillon)->count();
            $prets = CampusPublicationProposal::query()->where('status', 'preparee')->whereHas('campus', fn ($q) => $q->active())->count();
            $retires = Campus::query()->where('publication', Publication::Retiree)->count();
            $blocs[] = [
                'cle' => 'sites_non_publies',
                'titre' => 'Sites non publiés',
                'definition' => 'Sites en brouillon sans première publication, distincts des fiches volontairement retirées et des publications à vérifier sur la page.',
                'total' => $brouillons,
                'unite' => 'brouillon(s)',
                'lien' => route('admin.catalogue.index', ['statut' => Publication::Brouillon->value]),
                'lien_libelle' => 'Voir les brouillons',
                'details' => [
                    ['libelle' => 'Premières publications préparées (prêtes à décider)', 'valeur' => $prets, 'lien' => null],
                    ['libelle' => 'Fiches retirées volontairement (hors brouillons)', 'valeur' => $retires, 'lien' => route('admin.catalogue.index', ['statut' => Publication::Retiree->value])],
                ],
            ];
        }

        if ($relecture || $publication) {
            $rubParEtat = CampusSectionProposal::query()
                ->where(fn ($q) => $q->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])->orWhere(fn ($r) => $r->chezEcole()))
                ->whereHas('campus', fn ($q) => $q->active())->toBase()->selectRaw('status, count(*) as nombre')->groupBy('status')->pluck('nombre', 'status');
            $rubRelire = $relecture ? $rubParEtat->only(['envoyee', 'precision'])->sum() : 0;
            $rubDiffuser = $rubParEtat->only(['acceptee', 'confirmee'])->sum();
            $rubConstater = $rubParEtat->get('diffusee', 0);
            $rubEchec = $rubParEtat->get('echec', 0);

            $formRelire = $relecture ? ProgramProposal::query()->whereIn('status', ['envoyee', 'precision'])->whereHas('campus', fn ($q) => $q->publiques()->ouvert())->count() : 0;
            $formDiffuser = ProgramProposal::query()->whereIn('status', ['acceptee', 'confirmee'])->whereHas('campus', fn ($q) => $q->publiques()->ouvert())->count();
            $formConstater = ProgramProposal::query()->where('status', 'diffusee')->whereHas('campus', fn ($q) => $q->active())->count();
            $formEchec = ProgramProposal::query()->where('status', 'echec')->whereHas('campus', fn ($q) => $q->active())->count();

            $horRelire = $relecture ? PageProposal::query()->whereIn('status', ['envoyee', 'precision'])->whereHas('campus', fn ($q) => $q->active())->count() : 0;
            $horDiffuser = $publication ? PageProposal::query()->where('status', 'acceptee')->whereHas('campus', fn ($q) => $q->active())->count() : 0;
            $horConstater = PageProposal::query()->where('status', 'diffusee')->whereHas('campus', fn ($q) => $q->active())->count();
            $horEchec = PageProposal::query()->where('status', 'echec')->whereHas('campus', fn ($q) => $q->active())->count();

            $accVerifier = ($decision || $publication) ? PublicationAgreement::query()->where('status', 'soumis')->whereHas('campus', fn ($q) => $q->active())->count() : 0;
            $accChezEcole = PublicationAgreement::query()->aConfirmer()->select('id');
            $accDiffuser = ($decision || $publication) ? PublicationAgreement::query()->where('status', 'verifie')->whereNotIn('id', $accChezEcole)->whereHas('campus', fn ($q) => $q->active())->count() : 0;
            $accConstater = PublicationAgreement::query()->where('status', 'diffuse')->whereHas('campus', fn ($q) => $q->active())->count();
            $accEchec = PublicationAgreement::query()->where('status', 'echec')->whereHas('campus', fn ($q) => $q->active())->count();

            $premConstater = CampusPublicationProposal::query()->where('status', 'publiee')->whereHas('campus', fn ($q) => $q->active())->count();
            $premEchec = CampusPublicationProposal::query()->where('status', 'echec')->whereHas('campus', fn ($q) => $q->active())->count();

            $detailsModifs = [
                ['libelle' => $relecture ? 'Rubriques à relire ou diffuser' : 'Rubriques acceptées à diffuser', 'valeur' => $rubRelire + $rubDiffuser, 'lien' => route('admin.rubriques.index')],
                ['libelle' => $relecture ? 'Formations à relire ou diffuser' : 'Formations acceptées à diffuser', 'valeur' => $formRelire + $formDiffuser, 'lien' => route('admin.formations.index')],
            ];
            if ($relecture) {
                $detailsModifs[] = ['libelle' => 'Horaires à relire', 'valeur' => $horRelire, 'lien' => route('admin.relecture')];
            }
            if ($publication) {
                $detailsModifs[] = ['libelle' => 'Horaires acceptés à diffuser', 'valeur' => $horDiffuser, 'lien' => route('admin.publication.index')];
            }
            if ($decision || $publication) {
                $detailsModifs[] = ['libelle' => 'Accords à vérifier ou diffuser', 'valeur' => $accVerifier + $accDiffuser, 'lien' => route('admin.accords')];
            }

            $totalConstater = $rubConstater + $formConstater + $horConstater + $accConstater + $premConstater;
            $totalEchec = $rubEchec + $formEchec + $horEchec + $accEchec + $premEchec;
            $detailsModifs[] = ['libelle' => 'Publiées, vérification prévue (tous circuits)', 'valeur' => $totalConstater, 'lien' => route('admin.historique', ['statut' => 'diffusee'])];
            $detailsModifs[] = ['libelle' => 'Toujours pas visibles (tous circuits)', 'valeur' => $totalEchec, 'lien' => route('admin.historique', ['statut' => 'echec'])];

            $totalModifs = array_sum(array_map(static fn (array $d): int => (int) $d['valeur'], $detailsModifs));
            // Rien à faire pour NTanova tant que l'école n'a pas répondu.
            $formChezEcole = ProgramProposal::query()->chezEcole()->whereHas('campus', fn ($q) => $q->active())
                ->toBase()->selectRaw('status, count(*) as nombre')->groupBy('status')->pluck('nombre', 'status');
            $accordsChezEcole = PublicationAgreement::query()->aConfirmer()->whereHas('campus', fn ($q) => $q->active())->count();
            $recent = 'depuis '.CampusSectionProposal::JOURS_A_LIRE.' jours (hors total)';
            foreach ([
                'a_confirmer' => 'Envoyées à l’école, à confirmer (hors total)',
                'refusee' => 'Refusées par l’école '.$recent,
                'sans_reponse' => 'Sans réponse de l’école '.$recent,
            ] as $etat => $libelle) {
                $detailsModifs[] = ['libelle' => $libelle, 'valeur' => $rubParEtat->get($etat, 0) + $formChezEcole->get($etat, 0) + ($etat === 'a_confirmer' ? $accordsChezEcole : 0),
                    'lien' => route('admin.historique', ['statut' => $etat, 'origine' => 'ntanova'])];
            }

            $blocs[] = [
                'cle' => 'modifications',
                'titre' => 'Modifications et publications de pages',
                'definition' => 'Somme exacte des éléments ouverts dans votre périmètre (rubriques, formations, horaires, accords et vérifications de la page), reliée à chaque file dédiée.',
                'total' => $totalModifs,
                'unite' => 'élément(s)',
                'lien' => route('admin.rubriques.index'),
                'lien_libelle' => 'Ouvrir les rubriques',
                'details' => $detailsModifs,
            ];
        }

        if ($decision || $relecture) {
            $sansCycles = Campus::query()->active()->whereDoesntHave('cycles', fn ($q) => $q->actifs())->count();
            $sansGps = Campus::query()->publiques()->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude'))->count();
            $accordsExpires = 0;
            $accordsBientot = 0;
            $seuil30j = now('Africa/Brazzaville')->addDays(30)->toDateString();
            foreach (PublicationAgreement::query()->affiches()->cursor() as $accord) {
                if ($accord->expire()) {
                    $accordsExpires++;
                } elseif (filled($accord->payload['fin'] ?? null) && $accord->payload['fin'] <= $seuil30j) {
                    $accordsBientot++;
                }
            }

            $blocs[] = [
                'cle' => 'qualite',
                'titre' => 'Qualité et échéances du catalogue',
                'definition' => 'Sites actifs sans cycle renseigné, sites publiés sans GPS (hors carte) et accords publiés expirés ou arrivant à échéance sous 30 jours.',
                'total' => $sansCycles + $accordsExpires + $accordsBientot,
                'unite' => 'point(s) d’attention',
                'lien' => $decision ? route('admin.catalogue.index') : route('admin.rubriques.index'),
                'lien_libelle' => 'Consulter le catalogue',
                'details' => [
                    ['libelle' => 'Sites actifs sans cycle', 'valeur' => $sansCycles, 'lien' => null],
                    ['libelle' => 'Sites publiés hors carte (sans GPS)', 'valeur' => $sansGps, 'lien' => null],
                    ['libelle' => 'Accords expirés (masqués)', 'valeur' => $accordsExpires, 'lien' => ($decision || $publication) ? route('admin.accords') : null],
                    ['libelle' => 'Accords arrivant à échéance sous 30 j', 'valeur' => $accordsBientot, 'lien' => ($decision || $publication) ? route('admin.accords') : null],
                ],
            ];
        }

        if ($acces || $assistance) {
            $detailsAcces = [];
            $totalAcces = 0;
            if ($assistance) {
                $casAssistance = AccessCase::query()->dansLaFile('assistance')->count();
                $totalAcces += $casAssistance;
                $detailsAcces[] = ['libelle' => 'File d’assistance aux comptes', 'valeur' => $casAssistance, 'lien' => route('aide.assistance.index')];
            }
            if ($acces) {
                $reps = RepresentationRequest::query()->ouvertes()->count();
                $litiges = GovernanceCase::query()->whereNull('closed_at')->count();
                $candidatures = RelayApplication::query()->where('status', 'attente')->count();
                $invitations = SchoolInvitation::query()->encoreOffertes()->count();
                $casAcces = AccessCase::query()->dansLaFile('acces')->count();
                $totalAcces += $reps + $litiges + $candidatures + $casAcces;
                $detailsAcces[] = ['libelle' => 'Demandes de représentation ouvertes', 'valeur' => $reps, 'lien' => route('admin.representation.index')];
                $detailsAcces[] = ['libelle' => 'Litiges de gouvernance ouverts', 'valeur' => $litiges, 'lien' => route('admin.gouvernance.index')];
                $detailsAcces[] = ['libelle' => 'Candidatures relais à examiner', 'valeur' => $candidatures, 'lien' => route('admin.relais')];
                $detailsAcces[] = ['libelle' => 'Difficultés transmises aux accès', 'valeur' => $casAcces, 'lien' => route('aide.acces.index')];
                $detailsAcces[] = ['libelle' => 'Invitations en attente (non expirées)', 'valeur' => $invitations, 'lien' => route('admin.invitations.index')];
            }

            $blocs[] = [
                'cle' => 'acces',
                'titre' => 'Accès, représentation et assistance',
                'definition' => 'Dossiers d’accès, représentation, gouvernance, candidatures et assistance filtrés selon vos droits.',
                'total' => $totalAcces,
                'unite' => 'dossier(s)',
                'lien' => $acces ? route('admin.representation.index') : route('aide.assistance.index'),
                'lien_libelle' => $acces ? 'Ouvrir les accès' : 'Ouvrir l’assistance',
                'details' => $detailsAcces,
            ];
        }

        if ($decision) {
            $missionsOuvertes = RelayMission::query()->where('status', 'ouverte')->count();
            $gagne = (int) RelayPayoutCredit::query()->actifs()->sum('amount_xaf');
            $verse = (int) RelayPayoutTransfer::query()->actifs()->sum('amount_xaf');
            $soldeTotal = $gagne - $verse;
            $blocs[] = [
                'cle' => 'terrain',
                'titre' => 'Terrain et solde des relais',
                'definition' => 'Missions ouvertes et somme exacte des soldes actifs (gains valides moins versements valides, annulations exclues).',
                'total' => $missionsOuvertes,
                'unite' => 'mission(s) ouverte(s)',
                'lien' => route('admin.missions.index', ['statut' => 'ouverte']),
                'lien_libelle' => 'Voir les missions ouvertes',
                'details' => [
                    ['libelle' => 'Solde cumulé dû aux relais', 'valeur' => number_format($soldeTotal, 0, ',', ' ').' FCFA', 'lien' => route('admin.paie.index')],
                ],
            ];
        }

        if ($estAdmin) {
            $messagesPublics = PublicRequest::query()->whereNull('closed_at')->whereNull('spam_since')->count();
            $blocs[] = [
                'cle' => 'messages_publics',
                'titre' => 'Messages publics reçus',
                'definition' => 'Demandes envoyées via Contact ou Contribuer en attente de traitement (hors échanges privés école/famille).',
                'total' => $messagesPublics,
                'unite' => 'message(s)',
                'lien' => route('admin.messages.index'),
                'lien_libelle' => 'Ouvrir les messages reçus',
                'details' => [],
            ];
        }

        return [
            'calcule_a' => now('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH:mm').' (heure de Brazzaville)',
            'blocs' => $blocs,
        ];
    }
}
