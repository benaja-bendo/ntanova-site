<?php

namespace App\Actions\Rubriques;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Messages\AvancerRetrait;
use App\Actions\Pages\NiveauDePage;
use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PublicRequest;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use App\Support\Enseignement;
use App\Support\InterventionAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProposerRubrique
{
    public function __construct(
        private ContenuRubrique $contenu,
        private ElementRubrique $element,
        private ComparerRubrique $comparer,
        private VerifierRepresentationSite $representation,
        private PrevenirEcole $prevenir,
    ) {}

    /** @return array{0:Campus,1:?SchoolMembership} */
    public function site(User $acteur, string $siteId, ?string $mandatId = null, bool $verrou = false): array
    {
        if ($mandatId === null) {
            abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier_sans_compte'), 403);
            $requete = Campus::query()->active()->with('institution');
            if ($verrou) {
                $requete->lockForUpdate();
            }

            return [$requete->findOrFail($siteId), null];
        }

        if ($intervention = InterventionAdmin::parIdPour($acteur, $mandatId)) {
            $requeteSite = Campus::query()->active()->where('institution_id', $intervention->institution_id)->with('institution');
            if ($verrou) {
                $requeteSite->lockForUpdate();
            }

            return [$requeteSite->findOrFail($siteId), InterventionAdmin::mandatVirtuel($intervention)];
        }

        $requeteMandat = SchoolMembership::query()->disponibles($acteur)->with('fonction');
        if ($verrou) {
            $requeteMandat->sharedLock();
        }
        $mandat = $requeteMandat->findOrFail($mandatId);
        $requeteSite = Campus::query()->active()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerSite)->with('institution');
        if ($verrou) {
            $requeteSite->lockForUpdate();
        }

        return [$requeteSite->findOrFail($siteId), $mandat];
    }

    public function verifierCommun(User $acteur, Campus $site, ?SchoolMembership $mandat): void
    {
        abort_unless($mandat === null || $this->peutCommun($acteur, $site, $mandat), 403);
    }

    /** Ce qui est commun à plusieurs sites revient à la direction de l'établissement, pas à celle d'un seul site. */
    public function peutCommun(User $acteur, Campus $site, SchoolMembership $mandat): bool
    {
        if ($mandat->estIntervention()) {
            return true;
        }

        return Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerCommun)->whereKey($site->id)->exists()
            && ($mandat->campus_id === null || Campus::query()->active()
                ->where('institution_id', $site->institution_id)->whereKeyNot($site->id)->doesntExist());
    }

    /** Seul un relevé de terrain relu par NTanova peut dire « vu sur place » (`$surPlace`), jamais une école.
     * @param  array<string,mixed>  $champs
     */
    public function enregistrer(User $acteur, string $siteId, string $rubrique, ?string $mandatId, array $champs, ?UploadedFile $fichier = null, bool $surPlace = false): CampusSectionProposal
    {
        abort_unless(array_key_exists($rubrique, CampusSectionProposal::RUBRIQUES), 404);
        abort_if($surPlace && $mandatId !== null, 403);

        return DB::transaction(function () use ($acteur, $siteId, $rubrique, $mandatId, $champs, $fichier, $surPlace): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->site($agent, $siteId, $mandatId, true);
            $estIntervention = $mandat !== null && $mandat->estIntervention();
            $parEcole = $mandat !== null && ! $estIntervention;
            if ($parEcole && ! $site->optionActive($rubrique)) {
                throw ValidationException::withMessages(['rubrique' => 'Cette rubrique est actuellement désactivée par l’administration NTanova pour cette école.']);
            }
            if ($rubrique === 'photos' && ($champs['kind'] ?? null) === 'logo') {
                $this->verifierCommun($agent, $site, $mandat);
            }
            if ($rubrique === 'mot_direction' && $mandat === null && ! $this->representation->aUnCompte($site)) {
                throw ValidationException::withMessages(['rubrique' => VerifierRepresentationSite::MOT_SANS_COMPTE]);
            }
            $valide = $this->contenu->validerEnregistrement($site, $rubrique, $champs, $mandat !== null, $fichier, $surPlace);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            $evidence = $valide['evidence'];
            if ($mandat === null || $estIntervention) {
                $provenance = array_filter([
                    'source_origin' => is_string($champs['source_origin'] ?? null) && trim($champs['source_origin']) !== '' ? trim($champs['source_origin']) : ($estIntervention ? 'intervention_admin' : null),
                    'source_label' => is_string($champs['source_label'] ?? null) && trim($champs['source_label']) !== '' ? mb_substr(trim($champs['source_label']), 0, 200) : null,
                    'source_reference' => is_string($champs['source_reference'] ?? null) && trim($champs['source_reference']) !== '' ? mb_substr(trim($champs['source_reference']), 0, 400) : ($estIntervention ? ($mandat->intervention->reason ?: 'Intervention NTanova') : null),
                    'source_date' => is_string($champs['source_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($champs['source_date'])) ? trim($champs['source_date']) : null,
                    'motif' => is_string($champs['motif'] ?? null) && trim($champs['motif']) !== '' ? mb_substr(trim($champs['motif']), 0, 400) : null,
                ], fn (mixed $v): bool => $v !== null);
                if ($provenance !== []) {
                    $evidence = ($evidence ?? []) + ['provenance' => $provenance];
                }
            }

            $ouvertes = $mandat === null ? DemandeEnAttente::ouvertes($site->id, $rubrique, true) : new Collection;
            if ($attente = DemandeEnAttente::contenu($ouvertes)) {
                $valide['payload'] = DemandeEnAttente::reprendre($site, $rubrique, $valide['payload'], $champs, $surPlace, $attente);
            }
            $direct = $estIntervention || ($parEcole && $site->peutPublierDirectement(false));
            $item = $this->preparer($agent, $site, $mandat, $rubrique, 'enregistrer', $valide['target_key'], $valide['payload'], $evidence, direct: $direct);
            if ($attente && ! $item->assistee()) {
                $item->evidence ??= $ouvertes->last()->evidence;
            }
            if (! $direct && ($deja = $this->dejaEnAttente($item, $ouvertes))) {
                return $deja;
            }
            // Une photo s'ajoute toujours, et la date d'une visite ne se lit pas dans la comparaison.
            if ($rubrique !== 'photos' && ! $surPlace && $this->comparer->sansEffet($item, $site)) {
                throw ValidationException::withMessages(['rubrique' => $ouvertes->isEmpty()
                    ? 'Ces renseignements figurent déjà sur la page.' : DemandeEnAttente::renoncer($ouvertes->last(), $agent)]);
            }
            // Une photo, une référence ou une actualité dit déjà d'où elle vient dans ses propres champs.
            if (! $estIntervention && $item->assistee() && $valide['evidence'] === null && mb_strlen($evidence['provenance']['source_reference'] ?? '') < 3) {
                throw ValidationException::withMessages(['source_reference' => 'Note d’où vient ce renseignement, par exemple « Appel de la directrice le 20 décembre ».']);
            }

            if ($direct) {
                return $this->appliquerDirectement($item, $site, $agent, $estIntervention);
            }

            return $this->envoyer($item, $agent, $ouvertes);
        }, 3);
    }

    /** Les photos de relevé encore à choisir : ni en attente, ni déjà sur la page. Retirée de la page, une photo redevient libre.
     * @return Collection<int,SchoolReportPhoto>
     */
    public function photosAChoisir(User $acteur, string $siteId): Collection
    {
        $photos = new Collection($this->relevesAvecPhotos($acteur, $siteId)->flatMap(fn (SchoolReport $releve): array => $releve->photos->all())->all());
        if ($photos->isEmpty()) {
            return $photos;
        }
        $enLigne = CampusMedia::query()->actifs()->where('campus_id', $siteId)->pluck('id');
        $prises = CampusSectionProposal::query()->where('campus_id', $siteId)->where('section', 'photos')->where('operation', 'enregistrer')->get()
            ->filter(fn (CampusSectionProposal $item): bool => in_array($item->status, CampusSectionProposal::EN_COURS, true) || $enLigne->contains($item->payload['media_id'] ?? null))
            ->map(fn (CampusSectionProposal $item): ?string => $item->evidence['photo_releve'] ?? null)->filter();

        return $photos->whereNotIn('id', $prises->all())->values();
    }

    /**
     * Pendant l'examen d'un relevé : ses photos qui peuvent montrer l'école, tant que la page n'en a pas. Sinon, pourquoi pas ici.
     *
     * @return array{choix:Collection<int,SchoolReportPhoto>,note:?string}
     */
    public function photosPourPageSansPhoto(SchoolReport $releve, Campus $site): array
    {
        $photos = $releve->photos()->whereIn('role', array_keys(SchoolReportPhoto::POUR_LA_PAGE))->orderByRaw("role <> 'signboard'")->orderBy('id')->get();
        $note = match (true) {
            $photos->isEmpty() || ! $site->isActive() => null,
            CampusMedia::query()->actifs()->where('campus_id', $site->id)->whereIn('kind', [...CampusMedia::EN_TETE, 'gallery'])->exists() => 'La page a déjà une photo.',
            CampusSectionProposal::query()->aSuivre()->where('campus_id', $site->id)->where('section', 'photos')->where('operation', 'enregistrer')->get()
                ->contains(fn (CampusSectionProposal $item): bool => ($item->payload['apres']['kind'] ?? null) !== 'logo') => 'Une photo attend déjà d’être relue.',
            default => null,
        };

        return ['choix' => $note === null && $site->isActive() ? $photos : new Collection, 'note' => $note];
    }

    /**
     * Les photos de relevé que montrent aujourd'hui les pages de ces sites.
     *
     * @param  iterable<string>  $sites
     * @return list<string>
     */
    public static function photosDeReleveEnLigne(iterable $sites): array
    {
        $enLigne = CampusMedia::query()->visibles()->whereIn('campus_id', $sites)->pluck('id');

        return $enLigne->isEmpty() ? [] : CampusSectionProposal::query()->whereIn('campus_id', $sites)->where('section', 'photos')->where('operation', 'enregistrer')->get()
            ->filter(fn (CampusSectionProposal $item): bool => $enLigne->contains($item->payload['media_id'] ?? null))
            ->map(fn (CampusSectionProposal $item): ?string => $item->evidence['photo_releve'] ?? null)->filter()->values()->all();
    }

    /** Les relevés rattachés à ce site, avec les photos qui peuvent montrer l'école. Son auteur n'y revient jamais lui-même.
     * @return Collection<int,SchoolReport>
     */
    private function relevesAvecPhotos(User $acteur, string $siteId): Collection
    {
        return SchoolReport::query()->where('campus_id', $siteId)->where('origin', 'relais')->where('status', 'rattache')
            ->where('author_id', '!=', $acteur->id)
            ->whereHas('photos', $montrables = fn (Builder|HasMany $q) => $q->whereIn('role', array_keys(SchoolReportPhoto::POUR_LA_PAGE)))
            ->with(['photos' => $montrables])->orderByDesc('created_at')->get();
    }

    /**
     * Une photo de relevé reste dans son dossier. Une copie, choisie à la main, est proposée à la page.
     *
     * @param  array<string,mixed>  $champs
     */
    public function photoDuReleve(User $acteur, string $siteId, string $photoId, array $champs): CampusSectionProposal
    {
        abort_unless($acteur->peutEnInterne('decider'), 403);
        // Le refus redit la case, mot pour mot : une photo de relevé est prise par NTanova, elle n'attend pas d'autre droit.
        Validator::make($champs, ['controle_personnes' => 'accepted'], ['controle_personnes.accepted' => 'Coche « Sans enfant ni personne reconnaissable » pour proposer cette photo.'])->validate();
        $releve = $this->relevesAvecPhotos($acteur, $siteId)->first(fn (SchoolReport $r): bool => $r->photos->contains('id', $photoId));
        $photo = $releve?->photos->find($photoId);
        abort_unless($releve && $photo, 404);
        $octets = $photo->octets();
        abort_if($octets === null, 503);

        $copie = (string) tempnam(sys_get_temp_dir(), 'nt_releve_');
        file_put_contents($copie, $octets);
        try {
            return $this->enregistrer($acteur, $siteId, 'photos', null, [
                'kind' => $champs['kind'] ?? null,
                'controle_personnes' => $champs['controle_personnes'] ?? null,
                'subject' => SchoolReportPhoto::POUR_LA_PAGE[$photo->role],
                'alt_text' => Str::limit(SchoolReportPhoto::ROLES[$photo->role].' · '.$releve->school_name, 157),
                'droit' => 'ntanova',
                'source' => 'Relevé sur place du '.Enseignement::date($photo->taken_at),
                'photo_releve' => $photo->id,
                'pris_le' => $photo->taken_at,
                'numero_enseigne' => $photo->role === 'signboard' && filled($releve->evidence['numeroEnseigne'] ?? null),
            ], new UploadedFile($copie, 'releve', $photo->mime, null, true), true);
        } finally {
            @unlink($copie);
        }
    }

    public function retirer(User $acteur, string $siteId, string $rubrique, string $cible, ?string $mandatId): CampusSectionProposal
    {
        abort_unless(array_key_exists($rubrique, CampusSectionProposal::RUBRIQUES), 404);

        return DB::transaction(function () use ($acteur, $siteId, $rubrique, $cible, $mandatId): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->site($agent, $siteId, $mandatId, true);
            $estIntervention = $mandat !== null && $mandat->estIntervention();
            $parEcole = $mandat !== null && ! $estIntervention;
            if ($parEcole && ! $site->optionActive($rubrique)) {
                throw ValidationException::withMessages(['rubrique' => 'Cette rubrique est actuellement désactivée par l’administration NTanova pour cette école.']);
            }
            $valide = $this->contenu->validerRetrait($site, $rubrique, $cible);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            $direct = $estIntervention || ($parEcole && $site->peutPublierDirectement(false));
            $ouvertes = $mandat === null ? DemandeEnAttente::ouvertes($site->id, $rubrique, true) : new Collection;
            $item = $this->preparer($agent, $site, $mandat, $rubrique, 'retirer', $valide['target_key'], $valide['payload'], null, direct: $direct);

            if ($direct) {
                return $this->appliquerDirectement($item, $site, $agent, $estIntervention);
            }

            return $this->dejaEnAttente($item, $ouvertes) ?? $this->envoyer($item, $agent, $ouvertes);
        }, 3);
    }

    /** Une photo ou un numéro ; le mot de la direction, seulement quand une personne vérifiée l'a demandé pour cette école. */
    public function retirerEnUrgence(User $acteur, string $siteId, string $rubrique, string $cible, string $motif, ?string $mandatId, ?PublicRequest $demande = null): CampusSectionProposal
    {
        abort_unless(in_array($rubrique, ['photos', 'telephone'], true) || ($rubrique === 'mot_direction' && $mandatId === null && $demande !== null
            && AvancerRetrait::verifiee($demande) && AvancerRetrait::concerne($demande, $rubrique) && $demande->campus_id === $siteId), 404);
        $valideMotif = Validator::make(['motif' => trim($motif)], [
            'motif' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'motif.required' => 'Il manque la raison du retrait urgent (3 à 500 caractères).',
            'motif.min' => 'La raison du retrait urgent est trop courte : il faut 3 caractères au moins.',
        ])->validate()['motif'];

        return DB::transaction(function () use ($acteur, $siteId, $rubrique, $cible, $valideMotif, $mandatId): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->site($agent, $siteId, $mandatId, true);
            $valide = $this->contenu->validerRetrait($site, $rubrique, $cible);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            // Le site est verrouillé : un double appui, un autre motif ou un second envoi au même moment retrouvent la demande déjà ouverte.
            return $this->retraitOuvert($site, $mandat, $rubrique, $valide['target_key'], $valide['touche_commun'] ?? false)
                ?? $this->envoyer($this->preparer($agent, $site, $mandat, $rubrique, 'retirer', $valide['target_key'], $valide['payload'], null, true, $valideMotif), $agent);
        }, 3);
    }

    /** L'école et NTanova gardent chacune la leur : refuser celle de l'une ne remet pas en ligne ce que l'autre cache. */
    private function retraitOuvert(Campus $site, ?SchoolMembership $mandat, string $rubrique, string $cible, bool $commun): ?CampusSectionProposal
    {
        return CampusSectionProposal::query()->where(['section' => $rubrique, 'operation' => 'retirer', 'target_key' => $cible, 'urgent' => true])
            ->where($commun ? ['institution_id' => $site->institution_id] : ['campus_id' => $site->id])
            ->when($mandat === null, fn ($q) => $q->whereNull('membership_id'), fn ($q) => $q->where('membership_id', $mandat?->id)->where('membership_revision', $mandat?->revision))
            ->whereIn('status', CampusSectionProposal::EN_COURS)->oldest()->first();
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>|null  $evidence
     */
    private function preparer(
        User $agent,
        Campus $site,
        ?SchoolMembership $mandat,
        string $rubrique,
        string $operation,
        ?string $cible,
        array $payload,
        ?array $evidence,
        bool $urgent = false,
        ?string $motifUrgent = null,
        bool $direct = false,
    ): CampusSectionProposal {
        $estIntervention = $mandat !== null && $mandat->estIntervention();
        $mandatReel = $estIntervention ? null : $mandat;
        $fonction = $mandatReel?->school_function_id ? SchoolFunction::query()->sharedLock()->findOrFail($mandatReel->school_function_id) : null;
        $item = new CampusSectionProposal;
        $item->campus_id = $site->id;
        $item->institution_id = $site->institution_id;
        $item->section = $rubrique;
        $item->operation = $operation;
        $item->target_key = $cible;
        $item->base_version = $site->page_version;
        $item->status = 'envoyee';
        $item->urgent = $urgent;
        $item->direct_publication = $direct;
        $item->urgent_reason = $motifUrgent;
        $item->author_id = $agent->id;
        $item->confirmed_by = $mandatReel ? $agent->id : null;
        $item->membership_id = $mandatReel?->id;
        $item->membership_revision = $mandatReel?->revision;
        $item->function_revision = $fonction?->revision;
        $item->payload = $payload + [ElementRubrique::AVANT => $this->element->valeur($site, $rubrique, $operation, $cible, $payload)];
        $item->evidence = $evidence;
        // Un retrait urgent ou une publication directe n'attend personne.
        if ($mandat === null && ! $urgent && ! $direct && $this->representation->ecoleConfirme($site)) {
            $item->envoyerAEcole();
        }

        return $item;
    }

    /** Applique immédiatement la modification sur la page publique tout en gardant la trace complète en base. */
    private function appliquerDirectement(CampusSectionProposal $item, Campus $site, User $agent, bool $estIntervention): CampusSectionProposal
    {
        $item->id ??= (string) Str::uuid();
        $niveaux = app(NiveauDePage::class);
        $this->element->verrouillerCommun($item, $site);
        $ouis = $niveaux->retenir($site, $this->element->estCommun($item));
        $this->contenu->appliquer($item, $site, $agent);
        $site->page_version++;
        $site->save();
        $niveaux->prolonger($ouis, $item->membership_id);

        $instant = now();
        $item->direct_publication = true;
        $item->decided_by = $agent->id;
        $item->decided_at = $instant;
        $item->published_by = $agent->id;
        $item->published_at = $instant;
        $item->observed_at = $instant;
        $item->status = 'constatee';
        $item->save();
        $this->element->noterPublication($item, $site);
        $item->tracer($agent, $estIntervention ? 'publier_intervention' : 'publier_direct');

        return $item;
    }

    /** @param Collection<int,CampusSectionProposal>|null $remplacees Celles dont cette demande prend la place. */
    private function envoyer(CampusSectionProposal $item, User $agent, ?Collection $remplacees = null): CampusSectionProposal
    {
        if ($remplacees === null || $remplacees->isEmpty()) {
            if ($deja = $this->dejaEnvoyee($item)) {
                return $deja;
            }
        } else {
            DemandeEnAttente::remplacer($remplacees, $agent);
            $item->remplacees = array_values($remplacees->all());
        }
        $item->save();
        $item->tracer($agent, match (true) {
            $item->urgent => 'retrait_urgent',
            $item->assistee() => 'envoyer_ecole',
            default => 'envoyer',
        });
        if ($item->assistee()) {
            $this->prevenir->handle($item);
        } elseif ($item->urgent && $item->membership_id === null) {
            $this->prevenir->retrait(Campus::query()->with('institution')->findOrFail($item->campus_id),
                ['telephone' => 'un numéro de téléphone', 'mot_direction' => 'le mot de la direction'][$item->section] ?? 'une photo', $agent, $this->element->estCommun($item));
        }

        return $item;
    }

    /** La dernière demande en attente dit déjà la même chose. Chez l'école, une autre source privée ne la lui fait pas relire.
     * @param  Collection<int,CampusSectionProposal>  $ouvertes
     */
    private function dejaEnAttente(CampusSectionProposal $item, Collection $ouvertes): ?CampusSectionProposal
    {
        $derniere = $ouvertes->last();

        return $derniere !== null && $derniere->operation === $item->operation && $derniere->assistee() === $item->assistee()
            && self::empreinte($derniere->payload) === self::empreinte($item->payload)
            && ($item->assistee() || self::empreinte($derniere->evidence) === self::empreinte($item->evidence)) ? $derniere : null;
    }

    private static function empreinte(mixed $valeur): string
    {
        $ranger = function (mixed $valeur) use (&$ranger): mixed {
            if (! is_array($valeur)) {
                return $valeur;
            }
            ksort($valeur);

            return array_map($ranger, $valeur);
        };

        return (string) json_encode($ranger($valeur));
    }

    /** La même demande, de la même personne, encore en cours : un second envoi n'en crée pas une autre. */
    private function dejaEnvoyee(CampusSectionProposal $item): ?CampusSectionProposal
    {
        $empreinte = fn (CampusSectionProposal $demande): string => self::empreinte([$demande->payload, $demande->evidence, $demande->urgent_reason]);
        $attendue = $empreinte($item);

        return CampusSectionProposal::query()
            ->where(['campus_id' => $item->campus_id, 'section' => $item->section, 'operation' => $item->operation,
                'target_key' => $item->target_key, 'author_id' => $item->author_id, 'membership_id' => $item->membership_id,
                'membership_revision' => $item->membership_revision, 'urgent' => $item->urgent])
            ->whereIn('status', CampusSectionProposal::EN_COURS)->get()
            ->first(fn (CampusSectionProposal $autre): bool => $empreinte($autre) === $attendue);
    }
}
