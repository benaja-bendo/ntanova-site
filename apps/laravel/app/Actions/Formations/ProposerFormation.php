<?php

namespace App\Actions\Formations;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProposerFormation
{
    /** Ce que NTanova relit avant de publier seul, ou avant d'écrire à l'école : une preuve ne sert jamais à l'autre geste. */
    private const AVEC_SOURCE = ['publication', 'confirmation'];

    public function __construct(
        private ContenuFormation $contenu,
        private ElementFormation $element,
        private VerifierRepresentationSite $representation,
        private PrevenirEcole $prevenir,
    ) {}

    /** @return array{Campus,?SchoolMembership} */
    public function site(User $acteur, string $siteId, ?string $mandatId, bool $verrou = false): array
    {
        if (! $mandatId) {
            abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier_sans_compte'), 403);
            $site = Campus::query()->active()->with('institution')
                ->when($verrou, fn ($q) => $q->lockForUpdate())->findOrFail($siteId);

            return [$site, null];
        }
        if ($intervention = InterventionAdmin::parIdPour($acteur, $mandatId)) {
            $site = Campus::query()->active()->where('institution_id', $intervention->institution_id)->with('institution')
                ->when($verrou, fn ($q) => $q->lockForUpdate())->findOrFail($siteId);

            return [$site, InterventionAdmin::mandatVirtuel($intervention)];
        }
        $site = Campus::query()->active()->ouvert()->with('institution')
            ->when($verrou, fn ($q) => $q->lockForUpdate())->findOrFail($siteId);
        $mandat = SchoolMembership::query()->disponibles($acteur)->covering($site)->with(['institution', 'campus'])
            ->when($verrou, fn ($q) => $q->sharedLock())->findOrFail($mandatId);
        if ($mandat->school_function_id) {
            $mandat->setRelation('fonction', SchoolFunction::query()->when($verrou, fn ($q) => $q->sharedLock())->findOrFail($mandat->school_function_id));
        }
        abort_unless($acteur->can('propose', [$site, $mandat]), 404);

        return [$site, $mandat];
    }

    /** @return array<string,mixed> */
    public function ouvrir(User $acteur, Campus $site, ?SchoolMembership $mandat, string $operation, ?string $programme, ?string $groupe, ?ProgramProposal $demande): array
    {
        abort_unless(isset(ProgramProposal::OPERATIONS[$operation]) && ($operation === 'creer') === ($programme === null)
            && in_array($operation, ['modifier_groupe', 'retirer_groupe'], true) === ($groupe !== null), 404);
        if ($demande) {
            abort_unless(! $mandat && $demande->status === 'recue' && $demande->author_id === $acteur->id
                && $demande->campus_id === $site->id, 409);
        }
        $formation = $programme ? CampusProgram::query()->actifs()->where('campus_id', $site->id)->findOrFail($programme) : null;
        $session = ContenuFormation::groupe($formation, $groupe);
        $contexte = [
            'auteur' => $acteur->id, 'site' => $site->id,
            'mandat' => $mandat?->id, 'revision_mandat' => $mandat?->revision, 'fonction' => $mandat?->fonction?->revision,
            'operation' => $operation, 'formation' => $programme, 'revision' => $formation?->revision, 'groupe' => $groupe,
            'demande' => $demande?->id, 'suivi' => $demande?->revision,
        ];

        return compact('site', 'mandat', 'operation', 'formation', 'session', 'contexte', 'demande');
    }

    /** @param array<string,mixed> $dossier */
    public function formulaire(array $dossier): string
    {
        return $this->sceller(['usage' => 'formulaire', 'envoi' => (string) Str::uuid(), 'contexte' => $dossier['contexte']]);
    }

    /**
     * NTanova qui publie seul, ou qui prépare pour l'école, scelle aussi sa source : l'aperçu d'une demande à relire
     * ne peut pas servir à publier.
     *
     * @param  array<string,mixed>  $dossier
     * @param  array<string,mixed>  $champs
     * @param  'apercu'|'publication'|'confirmation'  $usage
     * @return array{contenu:array<string,mixed>,provenance:array<string,string>|null,preuve:string}
     *
     * @throws ValidationException
     */
    public function apercu(array $dossier, array $champs, string $usage = 'apercu'): array
    {
        $avecSource = in_array($usage, self::AVEC_SOURCE, true);
        $formulaire = $this->verifier($dossier, $champs['preuve'] ?? null, 'formulaire');
        $provenance = $avecSource ? $this->contenu->provenance($champs) : null;
        $contenu = $this->contenu->preparer($dossier['site'], $dossier['operation'], $dossier['formation'], $dossier['contexte']['groupe'], $champs, $provenance);
        if ($dossier['demande'] && $contenu['date'] !== $dossier['demande']->evidence['recu']) {
            throw ValidationException::withMessages(['date' => 'La date doit correspondre à la réponse de l’établissement.']);
        }
        if ($avecSource && $dossier['operation'] === 'creer') {
            $this->contenu->verifierDoublon($dossier['site'], $contenu['apres']);
        }
        $preuve = $this->sceller(['usage' => $usage, 'contenu' => $contenu, 'provenance' => $provenance] + $formulaire);

        return compact('contenu', 'provenance', 'preuve');
    }

    /** @param array<string,mixed> $dossier
     * @param  array<string,mixed>  $champs
     *
     * @throws ValidationException
     */
    public function demander(User $acteur, array $dossier, array $champs): ProgramProposal
    {
        abort_if($dossier['mandat'] || $dossier['demande'], 403);
        $formulaire = $this->verifier($dossier, $champs['preuve'] ?? null, 'formulaire');
        $donnees = Validator::make($champs, [
            'manque' => ['required', Rule::in(array_keys(ProgramProposal::MANQUES))],
            'origine' => 'required|in:relecture,ecole,signalement',
            'question' => 'required|string|max:400',
            'suivi' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.ContenuFormation::jour()],
        ], [], ContenuFormation::NOMS)->validate();

        return DB::transaction(function () use ($acteur, $dossier, $formulaire, $donnees): ProgramProposal {
            $cible = $this->verrouiller($acteur, $dossier['contexte']);
            $question = ['origine' => $donnees['origine'], 'question' => $donnees['question']];
            $existant = ProgramProposal::query()->where('request_id', $formulaire['envoi'])->first();
            if ($existant) {
                abort_unless($existant->author_id === $acteur->id && $existant->evidence === $question, 409);

                return $existant;
            }
            $doublon = ProgramProposal::query()->where('campus_id', $cible['site']->id)
                ->where('program_id', $cible['formation']?->id)->where('session_code', $cible['contexte']['groupe'])
                ->where('missing', $donnees['manque'])->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS])
                ->lockForUpdate()->first();
            if ($doublon && ! $this->element->conflit($doublon)) {
                throw ValidationException::withMessages(['manque' => 'Une demande est déjà en cours pour ce renseignement. Retrouve-la dans le suivi.']);
            }
            $doublon?->forceFill(['status' => 'remplacee', 'revision' => $doublon->revision + 1])->save();
            $demande = $this->initialiser($formulaire, $cible);
            $demande->forceFill(['missing' => $donnees['manque'], 'evidence' => $question, 'follow_up_on' => $donnees['suivi'], 'status' => 'preparee'])->save();
            $demande->tracer($acteur, 'preparer');

            return $demande;
        }, 3);
    }

    /** Le seul texte sauvegardé provient de la prévisualisation scellée, avec ses propres versions.
     * @param  array<string,mixed>  $dossier
     */
    public function envoyer(User $acteur, array $dossier, string $preuve): ProgramProposal
    {
        $formulaire = $this->verifier($dossier, $preuve, 'apercu');
        $contenu = $formulaire['contenu'];

        return DB::transaction(function () use ($acteur, $dossier, $formulaire, $contenu): ProgramProposal {
            $cible = $this->verrouiller($acteur, $dossier['contexte']);
            abort_unless($cible['mandat'] || $cible['demande'], 403);
            $estIntervention = $cible['mandat'] !== null && $cible['mandat']->estIntervention();
            if ($cible['mandat'] !== null && ! $estIntervention && ! $cible['site']->optionActive('formations')) {
                throw ValidationException::withMessages(['formation' => 'La rubrique Formations est actuellement désactivée par l’administration NTanova pour cette école.']);
            }
            $existant = ProgramProposal::query()->where('request_id', $formulaire['envoi'])->first();
            if ($existant) {
                abort_unless($existant->author_id === $acteur->id && $existant->payload == $contenu, 409);

                return $existant;
            }
            $direct = $estIntervention || ($cible['mandat'] !== null && $cible['site']->peutPublierDirectement(false));
            $proposition = $cible['demande'] ?? $this->initialiser($formulaire, $cible, $estIntervention);
            if ($cible['demande']) {
                // La réponse est rédigée sur la version en ligne aujourd'hui, pas sur celle du jour de la question.
                $proposition->base_version = $cible['site']->page_version;
                $proposition->base_revision = $cible['contexte']['revision'];
                $proposition->revision++;
            }
            $proposition->forceFill([
                'payload' => $contenu,
                'proposed_at' => now(),
                'status' => 'envoyee',
                'direct_publication' => $direct,
                'follow_up_on' => $contenu['revoir'],
            ]);
            if ($direct) {
                $proposition->save();
                app(PublierFormation::class)->appliquerDirectement($proposition, $cible['site'], $acteur, $estIntervention);

                return $proposition;
            }
            // L'école a eu son compte pendant que NTanova écrivait : la demande part chez elle.
            if (! $cible['mandat'] && $this->representation->ecoleConfirme($cible['site'])) {
                $proposition->envoyerAEcole();
            }
            $proposition->save();
            $proposition->tracer($acteur, $proposition->assistee() ? 'envoyer_ecole' : 'envoyer');
            if ($proposition->assistee()) {
                $this->prevenir->handle($proposition);
            }

            return $proposition;
        }, 3);
    }

    /**
     * Ce que NTanova vient de relire part chez l'école, qui le confirmera. Rien ne paraît avant.
     *
     * @throws ValidationException
     */
    public function envoyerAEcole(User $acteur, string $siteId, string $preuve): ProgramProposal
    {
        return DB::transaction(function () use ($acteur, $siteId, $preuve): ProgramProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site] = $this->site($agent, $siteId, null, true);
            $item = $this->saisir($agent, $site, $preuve, 'confirmation');
            if (! $item->wasRecentlyCreated && ! $item->wasChanged()) {
                return $item;
            }
            if (! $this->representation->ecoleConfirme($site)) {
                throw ValidationException::withMessages(['representation' => 'Cette école n’a plus de compte. Rien n’a été envoyé : refais ta modification.']);
            }
            $this->element->conflit($item)?->bloquer('Rien n’a été envoyé : refais ta modification.');
            $this->prevenir->handle($item);

            return $item;
        }, 3);
    }

    /**
     * L'aperçu relu devient une proposition, avec sa source, site déjà verrouillé : à publier dans la même transaction
     * quand le fondateur agit seul, à confirmer par l'école quand elle a un compte.
     * Un deuxième appui sur le même aperçu rend la proposition du premier.
     *
     * @param  'publication'|'confirmation'  $usage
     *
     * @throws ValidationException
     */
    public function saisir(User $agent, Campus $site, string $preuve, string $usage): ProgramProposal
    {
        $seul = $usage === 'publication';
        $scelle = $this->desceller($preuve, $usage);
        $contexte = $scelle['contexte'];
        abort_unless($contexte['auteur'] === $agent->id && $contexte['site'] === $site->id, 409);
        $existant = ProgramProposal::query()->where('request_id', $scelle['envoi'])->first();
        if ($existant) {
            if (! ($seul ? $existant->founder_exception : $existant->assistee()) || $existant->payload != $scelle['contenu']) {
                // Revenu en arrière après l'envoi : le dire fait ferait croire que la nouvelle saisie est partie.
                throw ValidationException::withMessages(['formation' => $seul
                    ? 'Cette saisie a déjà été publiée. Pour la corriger, pars de la formation dans la liste.'
                    : 'Cette saisie est déjà partie à l’école. Pour la changer, annule-la dans le suivi, puis recommence.']);
            }

            return $existant;
        }
        $demande = $contexte['demande'] ? ProgramProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($contexte['demande']) : null;
        abort_unless(! $demande || ($demande->status === 'recue' && $demande->author_id === $agent->id && $demande->revision === $contexte['suivi']), 409);
        $proposition = $demande ?? $this->initialiser($scelle, compact('contexte', 'site'));
        $proposition->forceFill([
            'request_id' => $scelle['envoi'], 'base_version' => $site->page_version, 'base_revision' => $contexte['revision'],
            'evidence' => ($demande->evidence ?? []) + ['provenance' => $scelle['provenance']], 'payload' => $scelle['contenu'],
            'founder_exception' => $seul, 'proposed_at' => now(), 'status' => 'envoyee', 'follow_up_on' => $scelle['contenu']['revoir'],
        ]);
        if (! $seul) {
            $proposition->envoyerAEcole();
        }
        if ($demande) {
            $proposition->revision++;
        }
        $proposition->save();
        $proposition->tracer($agent, $seul ? 'envoyer' : 'envoyer_ecole');

        return $proposition;
    }

    /** @param array<string,mixed> $contexte
     * @return array<string,mixed> */
    private function verrouiller(User $acteur, array $contexte): array
    {
        $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
        [$site,$mandat] = $this->site($auteur, $contexte['site'], $contexte['mandat'], true);
        $demande = $contexte['demande'] ? ProgramProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($contexte['demande']) : null;
        $cible = $this->ouvrir($auteur, $site, $mandat, $contexte['operation'], $contexte['formation'], $contexte['groupe'], $demande);
        abort_unless($cible['contexte'] === $contexte, 409);

        return $cible;
    }

    /** @param array<string,mixed> $formulaire
     * @param array<string,mixed> $cible */
    private function initialiser(array $formulaire, array $cible, bool $estIntervention = false): ProgramProposal
    {
        $c = $cible['contexte'];
        $mandatReel = $estIntervention ? null : $c['mandat'];

        return (new ProgramProposal)->forceFill([
            'request_id' => $formulaire['envoi'], 'campus_id' => $c['site'], 'institution_id' => $cible['site']->institution_id,
            'operation' => $c['operation'], 'program_id' => $c['formation'], 'session_code' => $c['groupe'],
            'author_id' => $c['auteur'], 'confirmed_by' => $mandatReel ? $c['auteur'] : null,
            'membership_id' => $mandatReel, 'membership_revision' => $mandatReel ? $c['revision_mandat'] : null,
            'function_revision' => $mandatReel ? $c['fonction'] : null,
            'base_version' => $cible['site']->page_version, 'base_revision' => $c['revision'],
        ]);
    }

    /** @param array<string,mixed> $donnees */
    private function sceller(array $donnees): string
    {
        return Crypt::encryptString(json_encode($donnees, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @param array<string,mixed> $dossier
     * @return array<string,mixed> */
    private function verifier(array $dossier, mixed $preuve, string $usage): array
    {
        $valeurs = $this->desceller($preuve, $usage);
        abort_unless($valeurs['contexte'] === $dossier['contexte'], 409);

        return $valeurs;
    }

    /** @return array<string,mixed> */
    private function desceller(mixed $preuve, string $usage): array
    {
        abort_unless(is_string($preuve) && strlen($preuve) <= 500000, 409);
        try {
            $valeurs = json_decode(Crypt::decryptString($preuve), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(409);
        }
        abort_unless(($valeurs['usage'] ?? null) === $usage, 409);

        return $valeurs;
    }
}
