<?php

namespace App\Actions\Ecoles;

use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\RelayMission;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Support\Enseignement;
use Illuminate\Support\Facades\DB;

/**
 * Prévisualisation en lecture seule (aucune écriture en base) de l'impact d'une opération structurelle
 * (transfert de site, fusion de deux sites, scission d'établissement) pour préparer un arbitrage fondateur.
 */
final class SimulerOperationStructurelle
{
    public function __construct(private BlocagesDeSite $blocages) {}

    public const OPERATIONS = [
        'transferer_site' => 'Déplacer ce lieu dans une autre école',
        'fusionner_sites' => 'Fusionner ce site avec un autre site, qui resterait',
        'scinder_etablissement' => 'Séparer ce site dans un nouvel établissement',
    ];

    /**
     * @return array{
     *   operation: string,
     *   libelle: string,
     *   source: array<string,mixed>,
     *   cible: array<string,mixed>|null,
     *   objets_touches: array<string,int>,
     *   adresses: array<string,mixed>,
     *   risques: list<string>,
     *   reversible_en_simulation: bool
     * }
     */
    public function simuler(Campus $source, string $operation, ?Institution $cibleInstitution = null, ?Campus $cibleSite = null): array
    {
        $source->loadMissing('institution');
        $aliasesSource = DB::table('campus_aliases')->where('campus_id', $source->id)->count();

        $mandatsSite = SchoolMembership::query()->where('campus_id', $source->id)->whereNull('revoked_at')->count();
        $mandatsGlobauxSource = SchoolMembership::query()->where('institution_id', $source->institution_id)->whereNull('campus_id')->whereNull('revoked_at')->count();
        $titresGlobauxSource = SchoolOwnership::query()->where('institution_id', $source->institution_id)->whereNull('campus_id')->whereNull('revoked_at')->count();
        $invitationsOuvertes = SchoolInvitation::query()
            ->where('campus_id', $source->id)
            ->where('status', StatutInvitation::EnAttente)
            ->where('expires_at', '>', now())
            ->count();
        $demandesRep = RepresentationRequest::query()->where('campus_id', $source->id)->whereIn('status', ['envoyee', 'precision'])->count();
        $litiges = GovernanceCase::query()
            ->where('institution_id', $source->institution_id)
            ->whereNull('closed_at')
            ->count();

        $accordsActifs = PublicationAgreement::query()->where('campus_id', $source->id)->whereIn('status', [...PublicationAgreement::EN_ATTENTE, ...PublicationAgreement::EN_LIGNE])->whereNull('closed_at')->count();
        $medias = CampusMedia::query()->where('campus_id', $source->id)->count();
        $propositionsOuvertes = CampusSectionProposal::query()->where('campus_id', $source->id)->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])->count()
            + ProgramProposal::query()->where('campus_id', $source->id)->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS, ...ProgramProposal::A_VERIFIER])->count()
            + PageProposal::query()->where('campus_id', $source->id)->whereIn('status', PageProposal::OUVERTES)->count()
            + CampusPublicationProposal::query()->where('campus_id', $source->id)->whereIn('status', [...CampusPublicationProposal::OUVERTES, ...CampusPublicationProposal::A_VERIFIER])->count();
        $questions = SchoolEnquiry::query()->where('campus_id', $source->id)->count();
        $signalements = SchoolReport::query()->where('campus_id', $source->id)->count();
        $missions = RelayMission::query()->where('campus_id', $source->id)->count();

        $objets = [
            'alias_publics' => $aliasesSource,
            'medias' => $medias,
            'accords_et_demandes' => $accordsActifs,
            'propositions_ouvertes' => $propositionsOuvertes,
            'mandats_de_site' => $mandatsSite,
            'mandats_globaux_source' => $mandatsGlobauxSource,
            'titres_globaux_source' => $titresGlobauxSource,
            'invitations_ouvertes' => $invitationsOuvertes,
            'demandes_representation' => $demandesRep,
            'litiges_ouverts' => $litiges,
            'questions_familles' => $questions,
            'signalements_lies' => $signalements,
            'missions_liees' => $missions,
        ];

        $risques = [];
        if ($litiges > 0) {
            $risques[] = 'Un désaccord est ouvert sur qui représente cette école : attends qu’il soit réglé avant toute opération.';
        }
        if ($propositionsOuvertes > 0) {
            $risques[] = Enseignement::nombre($propositionsOuvertes, 'proposition', 'propositions').' en cours sur ce site : à terminer avant l’opération.';
        }
        if ($mandatsGlobauxSource > 0 || $titresGlobauxSource > 0) {
            $risques[] = 'Valable pour toute l’école de départ, et plus pour ce site après l’opération : '.$mandatsGlobauxSource.' accès et '.Enseignement::nombre($titresGlobauxSource, 'titre', 'titres').' de propriété.';
        }
        if ($accordsActifs > 0) {
            $risques[] = Enseignement::nombre($accordsActifs, 'accord pour le téléphone ou les prix est lié', 'accords pour le téléphone ou les prix sont liés').' à ce site : vérifie que la personne qui a dit oui représente toujours l’école.';
        }
        if ($invitationsOuvertes > 0 || $demandesRep > 0) {
            $risques[] = 'Encore en attente pour ce site : '.Enseignement::nombre($invitationsOuvertes, 'invitation', 'invitations').' et '.Enseignement::nombre($demandesRep, 'demande', 'demandes').' de compte.';
        }

        $cibleInfo = null;
        $adresses = [
            'numero_source' => $source->public_number,
            'slug_source' => $source->public_slug,
        ];

        if ($operation === 'transferer_site' && $cibleInstitution) {
            $mandatsGlobauxCible = SchoolMembership::query()->where('institution_id', $cibleInstitution->id)->whereNull('campus_id')->whereNull('revoked_at')->count();
            $titresGlobauxCible = SchoolOwnership::query()->where('institution_id', $cibleInstitution->id)->whereNull('campus_id')->whereNull('revoked_at')->count();
            $cibleInfo = [
                'type' => 'etablissement',
                'id' => $cibleInstitution->id,
                'nom' => $cibleInstitution->name,
                'mandats_globaux_cible' => $mandatsGlobauxCible,
                'titres_globaux_cible' => $titresGlobauxCible,
            ];
            // Le geste réel lit la même liste : ce qui se lit ici est exactement ce qui l'arrêterait.
            $risques = $this->blocages->deplacement($source, $cibleInstitution);
            $adresses['effet_adresse'] = $source->public_number
                ? 'Le nº '.$source->public_number.' reste sur ce lieu, et son adresse publique ne change pas.'
                : 'Ce lieu est en brouillon, sans numéro : aucune adresse publique ne changerait.';
        } elseif ($operation === 'fusionner_sites' && $cibleSite) {
            $cibleSite->loadMissing('institution');
            $cibleInfo = [
                'type' => 'site',
                'id' => $cibleSite->id,
                'nom' => $cibleSite->institution->name.' · '.$cibleSite->displayName(),
                'public_number' => $cibleSite->public_number,
                'publication' => $cibleSite->publication->value,
            ];
            if ($source->public_number && $cibleSite->public_number && $source->public_number !== $cibleSite->public_number) {
                $risques[] = 'Les deux pages ont chacune leur numéro (nº '.$source->public_number.' et nº '.$cibleSite->public_number.') : un seul restera, et l’autre adresse devra toujours y mener.';
            }
            if ($source->institution_id !== $cibleSite->institution_id) {
                $risques[] = 'Les deux sites sont dans deux établissements différents : l’historique, les accès et les questions des familles risquent de se mélanger.';
            }
            if ($questions > 0) {
                $risques[] = Enseignement::nombre($questions, 'question de famille est liée', 'questions de familles sont liées').' à ce site : à garder lisible, sans arriver à la mauvaise personne.';
            }
            $adresses['effet_adresse'] = $source->public_number
                ? 'Le nº '.$source->public_number.' ne servirait plus : son adresse mènerait à la page qui reste ('.($cibleSite->public_number ? 'nº '.$cibleSite->public_number : 'encore en brouillon').').'
                : 'Ce site est en brouillon, sans numéro : aucune adresse publique à garder.';
        } elseif ($operation === 'scinder_etablissement') {
            $autresSites = Campus::query()->where('institution_id', $source->institution_id)->whereKeyNot($source->id)->count();
            $cibleInfo = [
                'type' => 'nouvel_etablissement',
                'autres_sites_restants' => $autresSites,
            ];
            if ($autresSites === 0) {
                $risques[] = 'C’est le seul site de cet établissement : il n’y a rien à séparer.';
            }
            $adresses['effet_adresse'] = $source->public_number
                ? 'Le site conserve son nº '.$source->public_number.'. Le mot de la direction, commun aujourd’hui, sera à vérifier dans les deux établissements.'
                : 'Ce site est en brouillon, sans numéro : aucune adresse publique ne changerait.';
        }

        return [
            'operation' => $operation,
            'libelle' => self::OPERATIONS[$operation] ?? $operation,
            'source' => [
                'id' => $source->id,
                'nom' => $source->institution->name.' · '.$source->displayName(),
                'publication' => $source->publication->value,
                'public_number' => $source->public_number,
                'city' => $source->city,
            ],
            'cible' => $cibleInfo,
            'objets_touches' => $objets,
            'adresses' => $adresses,
            'risques' => $risques,
            'reversible_en_simulation' => true,
        ];
    }
}
