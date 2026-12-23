<?php

namespace App\Actions\Rubriques;

use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ProposerRubrique
{
    public function __construct(private ContenuRubrique $contenu, private ElementRubrique $element, private ComparerRubrique $comparer) {}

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

        $requeteMandat = SchoolMembership::query()->disponibles($acteur)->with('fonction');
        if ($verrou) {
            $requeteMandat->sharedLock();
        }
        $mandat = $requeteMandat->findOrFail($mandatId);
        $requeteSite = Campus::query()->publiques()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerSite)->with('institution');
        if ($verrou) {
            $requeteSite->lockForUpdate();
        }

        return [$requeteSite->findOrFail($siteId), $mandat];
    }

    public function verifierCommun(User $acteur, Campus $site, ?SchoolMembership $mandat): void
    {
        if ($mandat === null) {
            return;
        }
        $autorise = Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerCommun)->whereKey($site->id)->exists();
        if ($autorise && $mandat->campus_id !== null) {
            $autresSites = Campus::query()->active()
                ->where('institution_id', $site->institution_id)
                ->whereKeyNot($site->id)
                ->exists();
            abort_if($autresSites, 403);
        }
        abort_unless($autorise, 403);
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
            if ($rubrique === 'photos' && ($champs['kind'] ?? null) === 'logo') {
                $this->verifierCommun($agent, $site, $mandat);
            }
            $valide = $this->contenu->validerEnregistrement($site, $rubrique, $champs, $mandat !== null, $fichier, $surPlace);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            $evidence = $valide['evidence'];
            if ($mandat === null) {
                $provenance = array_filter([
                    'source_origin' => is_string($champs['source_origin'] ?? null) && trim($champs['source_origin']) !== '' ? trim($champs['source_origin']) : null,
                    'source_label' => is_string($champs['source_label'] ?? null) && trim($champs['source_label']) !== '' ? mb_substr(trim($champs['source_label']), 0, 200) : null,
                    'source_reference' => is_string($champs['source_reference'] ?? null) && trim($champs['source_reference']) !== '' ? mb_substr(trim($champs['source_reference']), 0, 400) : null,
                    'source_date' => is_string($champs['source_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($champs['source_date'])) ? trim($champs['source_date']) : null,
                    'motif' => is_string($champs['motif'] ?? null) && trim($champs['motif']) !== '' ? mb_substr(trim($champs['motif']), 0, 400) : null,
                ], fn (mixed $v): bool => $v !== null);
                if ($provenance !== []) {
                    $evidence = ($evidence ?? []) + ['provenance' => $provenance];
                }
            }

            $item = $this->preparer($agent, $site, $mandat, $rubrique, 'enregistrer', $valide['target_key'], $valide['payload'], $evidence);
            // Une photo s'ajoute toujours, et la date d'une visite ne se lit pas dans la comparaison.
            if ($rubrique !== 'photos' && ! $surPlace && $this->comparer->sansEffet($item, $site)) {
                throw ValidationException::withMessages(['rubrique' => 'Ces renseignements figurent déjà sur la page.']);
            }

            return $this->envoyer($item, $agent);
        }, 3);
    }

    public function retirer(User $acteur, string $siteId, string $rubrique, string $cible, ?string $mandatId): CampusSectionProposal
    {
        abort_unless(array_key_exists($rubrique, CampusSectionProposal::RUBRIQUES), 404);

        return DB::transaction(function () use ($acteur, $siteId, $rubrique, $cible, $mandatId): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->site($agent, $siteId, $mandatId, true);
            $valide = $this->contenu->validerRetrait($site, $rubrique, $cible);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            return $this->envoyer($this->preparer($agent, $site, $mandat, $rubrique, 'retirer', $valide['target_key'], $valide['payload'], null), $agent);
        }, 3);
    }

    public function retirerEnUrgence(User $acteur, string $siteId, string $rubrique, string $cible, string $motif, ?string $mandatId): CampusSectionProposal
    {
        abort_unless(in_array($rubrique, ['photos', 'telephone'], true), 404);
        $valideMotif = Validator::make(['motif' => trim($motif)], [
            'motif' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'motif.required' => 'Précisez la raison du retrait urgent (3 à 500 caractères).',
            'motif.min' => 'Précisez la raison du retrait urgent (3 caractères au moins).',
        ])->validate()['motif'];

        return DB::transaction(function () use ($acteur, $siteId, $rubrique, $cible, $valideMotif, $mandatId): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->site($agent, $siteId, $mandatId, true);
            $valide = $this->contenu->validerRetrait($site, $rubrique, $cible);
            if ($valide['touche_commun'] ?? false) {
                $this->verifierCommun($agent, $site, $mandat);
            }

            return $this->envoyer($this->preparer($agent, $site, $mandat, $rubrique, 'retirer', $valide['target_key'], $valide['payload'], null, true, $valideMotif), $agent);
        }, 3);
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
    ): CampusSectionProposal {
        $fonction = $mandat?->school_function_id ? SchoolFunction::query()->sharedLock()->findOrFail($mandat->school_function_id) : null;
        $item = new CampusSectionProposal;
        $item->campus_id = $site->id;
        $item->institution_id = $site->institution_id;
        $item->section = $rubrique;
        $item->operation = $operation;
        $item->target_key = $cible;
        $item->base_version = $site->page_version;
        $item->status = 'envoyee';
        $item->urgent = $urgent;
        $item->urgent_reason = $motifUrgent;
        $item->author_id = $agent->id;
        $item->confirmed_by = $mandat ? $agent->id : null;
        $item->membership_id = $mandat?->id;
        $item->membership_revision = $mandat?->revision;
        $item->function_revision = $fonction?->revision;
        $item->payload = $payload + [ElementRubrique::AVANT => $this->element->valeur($site, $rubrique, $operation, $cible, $payload)];
        $item->evidence = $evidence;

        return $item;
    }

    private function envoyer(CampusSectionProposal $item, User $agent): CampusSectionProposal
    {
        $item->save();
        $item->tracer($agent, $item->urgent ? 'retrait_urgent' : 'envoyer');

        return $item;
    }
}
