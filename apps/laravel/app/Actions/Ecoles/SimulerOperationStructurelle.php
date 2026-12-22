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
use Illuminate\Support\Facades\DB;

/**
 * Prévisualisation en lecture seule (aucune écriture en base) de l'impact d'une opération structurelle
 * (transfert de site, fusion de deux sites, scission d'établissement) pour préparer un arbitrage fondateur.
 */
final class SimulerOperationStructurelle
{
    public const OPERATIONS = [
        'transferer_site' => 'Transférer ce site vers un autre établissement',
        'fusionner_sites' => 'Fusionner ce site (source) dans un autre site (cible)',
        'scinder_etablissement' => 'Scinder ce site vers un nouvel établissement autonome',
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
            + CampusPublicationProposal::query()->where('campus_id', $source->id)->where('status', 'preparee')->count();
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
            $risques[] = 'Un ou plusieurs litiges de gouvernance sont ouverts sur l’établissement source : toute opération structurelle devrait être gelée jusqu’à résolution.';
        }
        if ($propositionsOuvertes > 0) {
            $risques[] = $propositionsOuvertes.' proposition(s) ouverte(s) sur ce site risquent de devenir incohérentes si elles ne sont pas soldées avant bascule.';
        }
        if ($mandatsGlobauxSource > 0 || $titresGlobauxSource > 0) {
            $risques[] = 'L’établissement source porte '.$mandatsGlobauxSource.' mandat(s) global(aux) et '.$titresGlobauxSource.' titre(s) de propriété global(aux) : détacher ce site réduit leur périmètre effectif.';
        }
        if ($accordsActifs > 0) {
            $risques[] = $accordsActifs.' accord(s) de publication (téléphone/frais) sont liés à ce site : vérifier la validité du signataire après l’opération.';
        }
        if ($invitationsOuvertes > 0 || $demandesRep > 0) {
            $risques[] = 'Des invitations ('.$invitationsOuvertes.') ou demandes de représentation ('.$demandesRep.') en attente pointent sur ce site.';
        }

        $cibleInfo = null;
        $adresses = [
            'numero_source' => $source->public_number,
            'slug_source' => $source->public_slug,
            'declencheur_bdd' => 'La contrainte PostgreSQL reserver_numero_public interdit de modifier un public_number déjà attribué sans procédure dédiée.',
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
            if ($mandatsGlobauxCible > 0 || $titresGlobauxCible > 0) {
                $risques[] = 'L’établissement cible possède '.$mandatsGlobauxCible.' mandat(s) global(aux) et '.$titresGlobauxCible.' titre(s) global(aux) qui couvriraient automatiquement ce site après transfert.';
            }
            if ($source->public_number) {
                $adresses['effet_adresse'] = 'Le numéro nº '.$source->public_number.' reste sur ce site ; si le slug change avec le nouveau nom d’école, un alias 301 sera nécessaire.';
            }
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
                $risques[] = 'Conflit de deux numéros publics distincts (nº '.$source->public_number.' et nº '.$cibleSite->public_number.') : un seul numéro survivra, l’autre devra rediriger durablement via campus_aliases (301).';
            }
            if ($source->institution_id !== $cibleSite->institution_id) {
                $risques[] = 'Les deux sites appartiennent à des établissements différents : risque de mélange d’historique, de mandats et de questions de familles.';
            }
            if ($questions > 0) {
                $risques[] = $questions.' question(s) de familles sont attachées au site source : prévoir leur conservation lisible sans exposer le fil à un mauvais destinataire.';
            }
            $adresses['effet_adresse'] = $source->public_number
                ? 'Le nº '.$source->public_number.' devra être archivé en alias vers le site cible ('.($cibleSite->public_number ? 'nº '.$cibleSite->public_number : 'brouillon').').'
                : 'Le site source est en brouillon sans numéro public : aucune redirection publique à maintenir.';
        } elseif ($operation === 'scinder_etablissement') {
            $autresSites = Campus::query()->where('institution_id', $source->institution_id)->whereKeyNot($source->id)->count();
            $cibleInfo = [
                'type' => 'nouvel_etablissement',
                'autres_sites_restants' => $autresSites,
            ];
            if ($autresSites === 0) {
                $risques[] = 'Ce site est le seul site de son établissement : une scission n’a d’intérêt que sur un établissement multi-sites.';
            }
            $adresses['effet_adresse'] = $source->public_number
                ? 'Le site conserve son nº '.$source->public_number.' ; le mot de la direction commun devra être vérifié sur les deux établissements résultants.'
                : 'Site en brouillon sans numéro public : séparation sans impact SEO.';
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
