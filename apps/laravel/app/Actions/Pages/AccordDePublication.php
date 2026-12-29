<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ElementRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AccordDePublication
{
    public function __construct(private ElementRubrique $rubriques, private VerifierRepresentationSite $representation, private NiveauDePage $niveaux, private PrevenirEcole $prevenir, private NumeroEnseigne $enseigne) {}

    /** L'édition, la décision de retrait et le lieu sont liés au formulaire présenté à cette personne. */
    public function preuve(Campus $site, SchoolMembership $mandat, RubriquePublique $section): string
    {
        $dernier = PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $section)->orderByDesc('edition')->first();

        return hash_hmac('sha256', json_encode([$site->id, $site->page_version, $site->institution_id, $section->value,
            $mandat->id, $mandat->user_id, $mandat->revision, $mandat->fonction?->revision, $dernier?->edition, $dernier?->revision], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** @param array<string,mixed> $champs */
    public function donner(User $auteur, string $mandatId, string $siteId, RubriquePublique $section, array $champs): PublicationAgreement
    {
        return DB::transaction(function () use ($auteur, $mandatId, $siteId, $section, $champs): PublicationAgreement {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $mandat = $this->autoriser($auteur, $mandatId, $site, $section);
            $estIntervention = $mandat->estIntervention();
            if (! $estIntervention && ! $site->optionActive($section->value)) {
                throw ValidationException::withMessages(['accord' => 'Cette rubrique est actuellement désactivée par l’administration NTanova pour cette école.']);
            }
            $contenu = $section->valider($champs);
            if (filled($champs['fin'] ?? null)) {
                $contenu += Validator::make($champs, ['fin' => 'required|date_format:Y-m-d|after_or_equal:'.now('Africa/Brazzaville')->toDateString()])->validate();
            }
            if (! $estIntervention || filled($champs['preuve'] ?? null)) {
                abort_unless(hash_equals($this->preuve($site, $mandat, $section), $champs['preuve'] ?? ''), 409);
            }
            $versions = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section);
            $direct = $site->peutPublierDirectement($estIntervention);
            if (! $direct && (clone $versions)->whereIn('status', PublicationAgreement::EN_ATTENTE)->exists()) {
                throw ValidationException::withMessages(['accord' => 'Retirez la proposition en cours avant d’en envoyer une autre.']);
            }
            $instant = now();
            $accord = new PublicationAgreement;
            $accord->forceFill([
                'campus_id' => $siteId,
                'source' => $estIntervention ? PublicationAgreement::NOTE : 'espace_ecole',
                'membership_id' => $estIntervention ? null : $mandatId,
                'author_id' => $auteur->id,
                'membership_revision' => $estIntervention ? null : $mandat->revision,
                'function_revision' => $estIntervention ? null : $mandat->fonction?->revision,
                'evidence' => $estIntervention ? [
                    'fonction' => 'Administration NTanova',
                    'canal' => 'intervention',
                    'nom' => $auteur->name,
                    'trace' => $mandat->intervention->reason ?: 'Intervention NTanova sur la page publique',
                ] : null,
                'edition' => (int) $versions->max('edition') + 1,
                'agreed_at' => $instant,
                'section' => $section,
                'payload' => $contenu,
                'direct_publication' => $direct,
            ]);
            if ($direct) {
                $accord->verified_by = $auteur->id;
                $accord->verified_at = $instant;
                $accord->published_by = $auteur->id;
                $accord->published_at = $instant;
                $accord->observed_at = $instant;
                $accord->status = 'constate';
            }
            $accord->fingerprint = $accord->empreinte();
            if ($direct) {
                $ouis = $this->niveaux->retenir($site);
                PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $section)
                    ->whereIn('status', [...PublicationAgreement::EN_ATTENTE, ...PublicationAgreement::EN_LIGNE])
                    ->whereNull('closed_at')->lockForUpdate()->get()
                    ->each(fn (PublicationAgreement $ancien) => $ancien->clore($auteur, 'remplace'));
                if ($section === RubriquePublique::Frais) {
                    $site->fees()->whereNull('retired_at')->update(['retired_at' => $instant]);
                } else {
                    $site->forceFill(['public_phone' => null, 'public_phone_agreed_on' => null])->save();
                }
                $accord->save();
                $site->page_version++;
                $site->save();
                $this->niveaux->prolonger($ouis, $accord->membership_id);
                $accord->tracer($auteur, $estIntervention ? 'publier_intervention' : 'publier_direct');
                if ($section === RubriquePublique::Telephone) {
                    $this->rubriques->reviserEnLigne($site, 'telephone');
                    $this->enseigne->fermerRetraits($site, $accord, $auteur);
                }

                return $accord;
            }
            $accord->save();
            $accord->tracer($auteur, 'accord');

            return $accord;
        }, 3);
    }

    /** @return bool Faux quand cette personne vient déjà de le retirer et que rien ne l'a remplacé : un deuxième appui ne refait rien. */
    public function retirer(User $auteur, string $mandatId, string $siteId, RubriquePublique $section, string $id, int $revision): bool
    {
        return DB::transaction(function () use ($auteur, $mandatId, $siteId, $section, $id, $revision): bool {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $this->autoriser($auteur, $mandatId, $site, $section);
            $accord = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section)->lockForUpdate()->findOrFail($id);
            if ($accord->status === 'retire' && $accord->closed_by === $auteur->id && $accord->revision - 1 === $revision
                && ! PublicationAgreement::query()->affiches()->where('campus_id', $siteId)->where('section', $section)->exists()) {
                return false;
            }
            abort_unless($accord->revision === $revision && ! $accord->closed_at, 409);
            $ouis = $this->niveaux->retenir($site);
            $accord->clore($auteur, 'retire');
            $this->niveaux->prolonger($ouis, $mandatId);

            return true;
        }, 3);
    }

    /**
     * L'école fait sien l'accord que NTanova avait noté pour elle : il suit alors son mandat, comme un accord donné ici.
     *
     * @throws ValidationException
     */
    public function confirmer(User $acteur, string $mandatId, string $siteId, RubriquePublique $section, string $id, int $revision): PublicationAgreement
    {
        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $section, $id, $revision): PublicationAgreement {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $mandat = $this->autoriser($acteur, $mandatId, $site, $section);
            $accord = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section)
                ->where('source', PublicationAgreement::NOTE)->lockForUpdate()->findOrFail($id);
            // Personne ne confirme au nom de l'école ce qu'il a noté lui-même chez NTanova.
            abort_if($accord->author_id === $acteur->id, 403);
            if ($accord->confirmed_at !== null && $accord->membership_id === $mandat->id && $revision === $accord->revision - 1) {
                return $accord;
            }
            if (! $accord->attendEcole() || $accord->revision !== $revision) {
                ConflitElement::dejaTraitee($accord->etat(true));
            }
            abort_unless($accord->intact(), 409);
            $accord->membership_id = $mandat->id;
            $accord->membership_revision = $mandat->revision;
            $accord->function_revision = $mandat->fonction?->revision;
            $accord->confirmed_at = now();
            $accord->revision++;
            $accord->fingerprint = $accord->empreinte();
            $accord->save();
            $accord->tracer($acteur, 'confirmer');

            return $accord;
        }, 3);
    }

    /** L'accord dont les familles lisent le contenu en ce moment, tel que la page le choisit. */
    public function enLigne(Campus $site, RubriquePublique $section): ?PublicationAgreement
    {
        if ($site->publication !== Publication::Publiee || $site->public_number === null) {
            return null;
        }
        $accord = PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->where('section', $section)->first();

        return $accord === null || $accord->expire() || $accord->lignes() === []
            || ($section === RubriquePublique::Telephone && $this->enseigne->masque($site, $accord->payload['numero'])) ? null : $accord;
    }

    public const NUMERO_RETIRE = 'Ce numéro a été retiré de la page. Pour le remettre, il faut une deuxième personne : l’école avec son compte, ou une autre personne qui a le rôle fondateur.';

    /** Ce qui empêche encore cette personne de publier un accord noté par NTanova ; null quand il peut paraître. */
    public function obstacle(PublicationAgreement $item, Campus $site, User $agent): ?string
    {
        return match (true) {
            $site->publication !== Publication::Publiee || $site->public_number === null => NoterAccord::PAGE_ABSENTE,
            $item->expire() => 'Le dernier jour autorisé par l’école est passé. Demande-lui un nouvel accord.',
            DesaccordOuvert::sur($site) => DesaccordOuvert::MOTIF,
            $item->confirmed_at === null && ($blocage = $this->representation->motifBlocage($site)) !== null => $blocage,
            $item->confirmed_at !== null && ! $this->confirmationValable($item, $site) => 'L’accès de la personne qui a confirmé a changé. Retire cet accord, puis demandes-en un nouveau.',
            $item->section === RubriquePublique::Telephone && CampusSectionProposal::query()->where('campus_id', $site->id)
                ->where('section', 'telephone')->where('urgent', true)->whereIn('status', CampusSectionProposal::EN_COURS)
                ->where('target_key', $item->payload['numero'])->exists() => 'Un retrait urgent de ce numéro est en cours. Termine-le ou refuse-le d’abord.',
            // Noté puis publié par la même personne, un numéro retiré reviendrait par une seule.
            $this->enseigne->attendQuelquUn($item, $site, $agent) => self::NUMERO_RETIRE,
            default => null,
        };
    }

    /** @param bool $partout Le numéro retiré ne revient pas par l'enseigne. */
    public function traiter(User $acteur, string $id, string $geste, int $revision, ?string $motif = null, bool $partout = false): void
    {
        DB::transaction(function () use ($acteur, $id, $geste, $revision, $motif, $partout): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            $publication = in_array($geste, ['publier', 'retirer', 'annuler'], true);
            abort_unless($agent->peutEnInterne($publication ? 'publier' : 'decider'), 403);
            $siteId = PublicationAgreement::query()->findOrFail($id)->campus_id;
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($siteId);
            $item = PublicationAgreement::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            if ($item->note()) {
                $this->traiterNote($agent, $site, $item, $geste, $revision, $motif, $partout);

                return;
            }
            abort_if($item->author_id === $agent->id, 403);
            abort_if($item->closed_at || $item->revision !== $revision, 409);

            if ($geste === 'retirer' || $geste === 'refuser') {
                abort_unless(filled($motif) && ($geste === 'retirer' || $item->status === 'soumis'), 409);
                $geste === 'retirer' ? $this->oter($item, $site, $agent, $motif) : $item->clore($agent, 'refuse', $motif);

                return;
            }

            abort_unless($site->isActive() && $item->intact() && ! $item->expire(), 409);
            DesaccordOuvert::exiger($site);
            $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($item->author_id);
            $mandat = $this->autoriser($auteur, $item->membership_id, $site, $item->section);
            abort_unless($mandat->revision === $item->membership_revision && $mandat->fonction?->revision === $item->function_revision, 409);

            if ($geste === 'verifier' && $item->status === 'soumis') {
                $item->verified_by = $agent->id;
                $item->verified_at = now();
                $item->status = 'verifie';
                $item->revision++;
                $item->save();
                $item->tracer($agent, $geste);
            } elseif ($geste === 'publier' && $item->status === 'verifie' && $item->verified_by &&
                Campus::query()->publiques()->whereKey($siteId)->exists()) {
                $this->mettreEnLigne($item, $site, $agent);
            } else {
                abort(409);
            }
        }, 3);
    }

    /**
     * Un accord noté par NTanova : le fondateur habilité le publie seul tant que l'école n'a pas de compte, et NTanova peut
     * toujours le retirer. Un deuxième appui ne refait rien.
     */
    private function traiterNote(User $agent, Campus $site, PublicationAgreement $item, string $geste, int $revision, ?string $motif, bool $partout): void
    {
        abort_unless(match ($geste) {
            'retirer' => true,
            'annuler' => $agent->peutEnInterne('publier_sans_compte'),
            // Une fois confirmé, c'est l'accord de l'école ; son auteur reste seul s'il en a le droit.
            'publier' => ($item->confirmed_at !== null && $item->author_id !== $agent->id) || $agent->peutEnInterne('publier_sans_compte'),
            default => false,
        }, 403);
        $dejaFait = $geste === 'publier'
            ? in_array($item->status, PublicationAgreement::EN_LIGNE, true) && $item->published_by === $agent->id
            : $item->status === 'retire' && $item->closed_by === $agent->id;
        if ($dejaFait && $revision === $item->revision - 1) {
            return;
        }
        if ($item->closed_at || $item->revision !== $revision || ($geste !== 'retirer' && $item->status !== 'verifie')) {
            ConflitElement::dejaTraitee($item->etat());
        }

        if ($geste === 'publier') {
            abort_unless($item->intact(), 409);
            if (($obstacle = $this->obstacle($item, $site, $agent)) !== null) {
                throw ValidationException::withMessages(['demande' => $obstacle]);
            }
            $this->mettreEnLigne($item, $site, $agent);

            return;
        }
        abort_unless($geste === 'annuler' ? $item->confirmed_at === null : filled($motif), 409);
        $this->oter($item, $site, $agent, $motif, $partout);
    }

    /** NTanova ôte une information sans rien ajouter : le oui de l'école vaut pour ce qui reste, et l'école est prévenue. */
    private function oter(PublicationAgreement $item, Campus $site, User $agent, ?string $motif, bool $partout = false): void
    {
        $affiche = in_array($item->status, PublicationAgreement::EN_LIGNE, true);
        $ouis = $this->niveaux->retenir($site);
        if ($partout && $item->section === RubriquePublique::Telephone) {
            $site->masquerNumero($item->payload['numero']);
            $site->page_version++;
            $site->save();
        }
        $item->clore($agent, 'retire', $motif);
        $this->niveaux->prolonger($ouis);
        if ($affiche) {
            $this->prevenir->retrait($site, $item->section === RubriquePublique::Telephone ? 'un numéro de téléphone' : 'des prix', $agent);
        }
    }

    /** Un accord vient de l'école, dans son espace ou au téléphone : son oui à la page le suit. */
    private function mettreEnLigne(PublicationAgreement $item, Campus $site, User $agent): void
    {
        $ouis = $this->niveaux->retenir($site);
        $ancien = PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $item->section)
            ->affiches()->lockForUpdate()->first();
        $ancien?->clore($agent, 'remplace');
        // Ne jamais revenir à une grille ou à un accord importé après le retrait de sa nouvelle édition.
        if ($item->section === RubriquePublique::Frais) {
            $site->fees()->whereNull('retired_at')->update(['retired_at' => now()]);
        } else {
            $site->forceFill(['public_phone' => null, 'public_phone_agreed_on' => null])->save();
        }
        $item->published_by = $agent->id;
        $item->published_at = now();
        $item->status = 'diffuse';
        $item->revision++;
        $item->save();
        $this->niveaux->prolonger($ouis, $item->membership_id);
        $item->tracer($agent, 'publier');
        if ($item->section === RubriquePublique::Telephone) {
            // Un numéro remis en ligne met fin au retrait qui l'avait ôté.
            $this->rubriques->reviserEnLigne($site, 'telephone');
            $this->enseigne->fermerRetraits($site, $item, $agent);
        }
    }

    /** La personne de l'école qui a confirmé garde son accès et son droit, sans changement depuis. */
    private function confirmationValable(PublicationAgreement $item, Campus $site): bool
    {
        $mandat = SchoolMembership::query()->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
            ->open()->covering($site)->permet($item->section->permission())->with('fonction')->sharedLock()->find($item->membership_id);

        return $mandat !== null && $mandat->revision === $item->membership_revision && $mandat->fonction?->revision === $item->function_revision;
    }

    /** Le mandat, encore ouvert, qui décide de cette information pour ce site. */
    public function autoriser(User $acteur, string $id, Campus $site, RubriquePublique $section): SchoolMembership
    {
        if ($intervention = InterventionAdmin::parIdPour($acteur, $id)) {
            abort_unless($intervention->institution_id === $site->institution_id, 404);

            return InterventionAdmin::mandatVirtuel($intervention);
        }

        $mandat = SchoolMembership::query()->disponibles($acteur)->covering($site)->sharedLock()->findOrFail($id);
        if ($mandat->school_function_id) {
            $mandat->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($mandat->school_function_id));
        }
        abort_unless(SchoolMembership::query()->autorise($acteur, $section->permission(), $mandat)->exists(), 404);

        return $mandat;
    }
}
