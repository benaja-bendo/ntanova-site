<?php

namespace App\Actions\Ecoles;

use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\RelayMission;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;

/**
 * Analyse les manques, informations vieillissantes et suivis déjà ouverts d'un site
 * afin d'éviter toute relance ou demande en doublon avant de mobiliser le terrain.
 */
final class DiagnostiquerManquesSite
{
    public function __construct(private RubriquesDuDossier $rubriques, private VerifierRepresentationSite $representation, private NumeroEnseigne $enseigne) {}

    /**
     * @return array{
     *   manques: list<array{cle:string,libelle:string,gravite:string,conseil:string}>,
     *   expirations: list<array{cle:string,libelle:string,date:string}>,
     *   suivis_ouverts: array{
     *     propositions_rubriques:int,
     *     propositions_formations:int,
     *     propositions_horaires:int,
     *     propositions_publication:int,
     *     accords_en_attente:int,
     *     missions_ouvertes:int,
     *     invitations_ouvertes:int,
     *     signalements_ouverts:int,
     *     total:int
     *   },
     *   recommandation_terrain: string
     * }
     */
    public function evaluer(Campus $site): array
    {
        $site->loadMissing(['institution', 'cycles' => fn ($q) => $q->actifs(), 'programs' => fn ($q) => $q->actifs(), 'fees' => fn ($q) => $q->actifs(), 'media' => fn ($q) => $q->actifs()]);

        $manques = [];
        $expirations = [];

        if (blank($site->city)) {
            $manques[] = ['cle' => 'ville', 'libelle' => 'Ville absente', 'gravite' => 'bloquant', 'conseil' => 'Renseigner la ville dans Localisation avant toute première publication.'];
        }
        if (blank($site->district) && blank($site->neighbourhood) && blank($site->landmark)) {
            $manques[] = ['cle' => 'repere', 'libelle' => 'Aucun quartier ni repère pratique', 'gravite' => 'utile', 'conseil' => 'Demander un repère simple à l’école ou par téléphone avant d’envoyer un relais.'];
        }
        if ($site->latitude === null || $site->longitude === null) {
            $manques[] = ['cle' => 'gps', 'libelle' => 'Pas de coordonnées GPS (publiable hors carte)', 'gravite' => 'info', 'conseil' => 'Le site peut être publié en liste sans GPS ; un relevé sur place reste facultatif.'];
        }
        if ($site->cycles->isEmpty()) {
            $manques[] = ['cle' => 'cycles', 'libelle' => 'Aucun cycle ou type de formation renseigné', 'gravite' => 'utile', 'conseil' => 'Compléter la rubrique Enseignement ou les formations.'];
        }

        $accordsPublies = PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->get();
        $accordTel = $accordsPublies->firstWhere('section', RubriquePublique::Telephone);
        $accordFrais = $accordsPublies->firstWhere('section', RubriquePublique::Frais);

        if (! $accordTel && blank($site->public_phone) && $this->enseigne->public($site) === null) {
            $manques[] = ['cle' => 'telephone', 'libelle' => blank($site->signboard_phone) ? 'Aucun numéro public ni numéro d’enseigne' : 'Aucun numéro public depuis un retrait urgent', 'gravite' => 'utile', 'conseil' => 'Recueillir un accord explicite de l’école pour publier un numéro.'];
        } elseif ($accordTel && $accordTel->expire()) {
            $expirations[] = ['cle' => 'telephone_expire', 'libelle' => 'Accord téléphone expiré (masqué du public)', 'date' => (string) ($accordTel->payload['fin'] ?? '')];
        } elseif ($accordTel && filled($accordTel->payload['fin'] ?? null) && $accordTel->payload['fin'] <= now('Africa/Brazzaville')->addDays(30)->toDateString()) {
            $expirations[] = ['cle' => 'telephone_bientot', 'libelle' => 'Accord téléphone arrivant à échéance sous 30 jours', 'date' => (string) $accordTel->payload['fin']];
        }

        $aFraisActifs = ($accordFrais && ! $accordFrais->expire()) || $site->fees->isNotEmpty();
        if (! $aFraisActifs) {
            $manques[] = ['cle' => 'frais', 'libelle' => 'Aucun tarif valide publié', 'gravite' => 'info', 'conseil' => 'Les frais ne se publient qu’avec accord exprès de l’école.'];
        } elseif ($accordFrais && $accordFrais->expire()) {
            $expirations[] = ['cle' => 'frais_expires', 'libelle' => 'Accord frais expiré (masqué du public et des filtres)', 'date' => (string) ($accordFrais->payload['fin'] ?? '')];
        } elseif ($accordFrais && filled($accordFrais->payload['fin'] ?? null) && $accordFrais->payload['fin'] <= now('Africa/Brazzaville')->addDays(30)->toDateString()) {
            $expirations[] = ['cle' => 'frais_bientot', 'libelle' => 'Accord frais arrivant à échéance sous 30 jours', 'date' => (string) $accordFrais->payload['fin']];
        }

        $aPhotoPublique = $site->media->isNotEmpty();
        if (! $aPhotoPublique) {
            $manques[] = ['cle' => 'photos', 'libelle' => 'Aucune photo publiée', 'gravite' => 'info', 'conseil' => 'Une photo extérieure ou validée par l’école aide les familles à reconnaître le lieu.'];
        }

        $aDirection = SchoolMembership::query()
            ->where('institution_id', $site->institution_id)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->exists();
        if (! $aDirection) {
            $manques[] = ['cle' => 'direction', 'libelle' => 'Aucun compte école actif sur ce site', 'gravite' => 'info', 'conseil' => 'Contacter l’école à distance (appel ou écrit vérifié) avant d’inviter sa direction.'];
        }

        $suivisOuverts = [
            'propositions_rubriques' => CampusSectionProposal::query()->where('campus_id', $site->id)->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])->count(),
            'propositions_formations' => ProgramProposal::query()->where('campus_id', $site->id)->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS, ...ProgramProposal::A_VERIFIER])->count(),
            'propositions_horaires' => PageProposal::query()->where('campus_id', $site->id)->whereIn('status', PageProposal::OUVERTES)->count(),
            'propositions_publication' => CampusPublicationProposal::query()->where('campus_id', $site->id)->ouvertes()->count(),
            'accords_en_attente' => PublicationAgreement::query()->where('campus_id', $site->id)->whereIn('status', PublicationAgreement::EN_ATTENTE)->count(),
            'missions_ouvertes' => RelayMission::query()->where('campus_id', $site->id)->where('status', 'ouverte')->count(),
            'invitations_ouvertes' => SchoolInvitation::query()
                ->where('institution_id', $site->institution_id)
                ->where('status', StatutInvitation::EnAttente)
                ->where('expires_at', '>', now())
                ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
                ->count(),
            'signalements_ouverts' => SchoolReport::query()->where('campus_id', $site->id)->whereIn('status', ['soumis', 'precision', 'examen'])->count(),
        ];
        $suivisOuverts['total'] = array_sum($suivisOuverts);

        // Une mise en ligne qui se vérifie toute seule n'attend personne.
        $attentes = $this->rubriques->chezEcole($site);
        if ($suivisOuverts['propositions_publication'] > 0) {
            // Chez l'école, sauf si la page a changé depuis : NTanova doit alors la préparer de nouveau.
            $attentes['premiere'] = CampusPublicationProposal::query()->where('campus_id', $site->id)->where('status', 'a_confirmer')->whereRaw('not '.CampusPublicationProposal::changee())->exists();
        }
        $blocage = $this->representation->blocage($site);
        $recommandation = match (true) {
            $site->publication === Publication::Retiree => 'La page est retirée : ne relance pas l’école tant que personne n’a décidé de la rouvrir.',
            in_array($blocage['nature'] ?? null, ['desaccord', 'representation'], true) => $blocage['motif'].' Ne relance pas l’école d’ici là.',
            $suivisOuverts['missions_ouvertes'] > 0 => 'Un relais a déjà une visite à faire. Une mission terrain est déjà ouverte sur ce site : ne pas en ouvrir une seconde en doublon.',
            in_array(false, $attentes, true) => 'Une demande est déjà à traiter chez NTanova : décide-la avant de relancer l’école.',
            $attentes !== [] || $suivisOuverts['invitations_ouvertes'] > 0 => 'C’est à l’école de répondre à une demande en cours : attends sa réponse, ou rappelle-la, avant d’en ouvrir une autre.',
            $aDirection => 'L’école a un compte : passe par son espace ou appelle-la, avant d’envoyer quelqu’un.',
            default => 'Rien n’est en cours : essaie d’abord une relance à distance, avant d’envoyer quelqu’un.',
        };

        return [
            'manques' => $manques,
            'expirations' => $expirations,
            'suivis_ouverts' => $suivisOuverts,
            'recommandation_terrain' => $recommandation,
        ];
    }
}
