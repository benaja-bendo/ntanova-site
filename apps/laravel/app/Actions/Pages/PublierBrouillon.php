<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\DemandeEnAttente;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\PhotoRetiree;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\QuiAgit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Préparation (geste 1) puis décision et diffusion initiale (geste 2) d'un brouillon de site.
 * Respecte la règle D1 (fondateur spécifiquement habilité sur une école sans représentation,
 * en deux gestes distincts et tracés, sans contourner les accords sensibles ni la représentation).
 */
final class PublierBrouillon
{
    /** Rubriques ordinaires admissibles lors d'une première publication sans accord scolaire spécifique. */
    public const RUBRIQUES_ADMISSIBLES = [
        'identite',
        'localisation',
        'enseignement',
        'equipements',
        'places_effectifs',
        'photos',
        'admissions',
        'agrements',
    ];

    /** La préparation que l'écran montrait ne vaut plus. */
    public const CHANGEE = 'Rien n’a été publié. La page a changé depuis que tu l’as préparée. Prépare la publication de nouveau, puis relis-la.';

    /** L'école a changé d'avis, ou dit non, pendant que l'écran restait ouvert. */
    public const ACCORD_RETIRE = 'L’école a retiré son accord. Rien n’a été publié.';

    public const REFUSEE = 'L’école a refusé cette page. Rien n’a été publié.';

    public function __construct(
        private AttribuerAdressePublique $adresses,
        private VerifierRepresentationSite $representation,
        private ContenuRubrique $contenu,
        private ElementRubrique $element,
        private FaireConfirmerPage $confirmation,
    ) {}

    /**
     * Évalue explicitement le minimum publiable, les éléments ajoutés/inconnus/inéligibles et les sites touchés.
     *
     * @param  list<string>|null  $propositionIds  null = toutes les propositions admissibles (aperçu) ; [] = aucune sélectionnée (refus si minimum non atteint).
     * @return array<string,mixed>
     */
    public function diagnostiquer(Campus $site, ?array $propositionIds = null): array
    {
        $site->loadMissing([
            'institution',
            'cycles' => fn ($q) => $q->actifs(),
            'programs' => fn ($q) => $q->actifs(),
            'fees' => fn ($q) => $q->actifs(),
            'media' => fn ($q) => $q->actifs(),
        ]);

        $toutesPropositions = CampusSectionProposal::query()
            ->where('campus_id', $site->id)
            ->whereNull('membership_id')
            ->whereIn('status', ['envoyee', 'acceptee'])
            ->orderBy('created_at')->orderBy('id')
            ->get();
        // Empilée avant une suivante qui dit tout ce qu'elle disait, une demande ne paraîtra pas : elle ne se propose plus.
        $couvertes = DemandeEnAttente::couvertes($toutesPropositions->where('operation', 'enregistrer')->values());
        $toutesPropositions = $toutesPropositions->diff($couvertes);

        $toutesAdmissibles = $toutesPropositions->filter(
            fn (CampusSectionProposal $p): bool => $p->operation === 'enregistrer' && in_array($p->section, self::RUBRIQUES_ADMISSIBLES, true)
        )->values();

        $ecartees = $toutesPropositions->reject(
            fn (CampusSectionProposal $p): bool => $p->operation === 'enregistrer' && in_array($p->section, self::RUBRIQUES_ADMISSIBLES, true)
        )->values();

        if ($propositionIds === null) {
            $admissibles = $toutesAdmissibles;
            $nonRetenues = collect();
            $propositionsInvalides = [];
        } else {
            $idsAdmissibles = $toutesAdmissibles->pluck('id')->all();
            $propositionsInvalides = array_values(array_diff($propositionIds, $idsAdmissibles));
            $admissibles = $toutesAdmissibles
                ->filter(fn (CampusSectionProposal $p): bool => in_array($p->id, $propositionIds, true))
                ->values();
            $nonRetenues = $toutesAdmissibles
                ->reject(fn (CampusSectionProposal $p): bool => in_array($p->id, $propositionIds, true))
                ->values();
        }

        $villeCandidate = $site->city;
        $repereCandidat = $site->landmark;
        $cyclesCandidats = $site->cycles->pluck('cycle')->all();
        $horairesCandidats = $site->shifts ?? [];
        $noteCandidate = $site->curriculum_note;
        $ajoutes = [];
        $toucheCommun = false;

        foreach ($admissibles as $p) {
            $apres = $p->payload['apres'] ?? [];
            $ajoutes[] = [
                'id' => $p->id,
                'section' => $p->section,
                'resume' => ContenuRubrique::resume($p),
                'revision' => $p->revision,
                'auteur' => $p->author_id,
            ];
            if ($p->section === 'localisation') {
                $villeCandidate = $apres['city'] ?? $villeCandidate;
                $repereCandidat = $apres['landmark'] ?? $repereCandidat;
            } elseif ($p->section === 'enseignement') {
                $cyclesCandidats = $apres['cycles'] ?? $cyclesCandidats;
                $horairesCandidats = $apres['shifts'] ?? $horairesCandidats;
                $noteCandidate = $apres['curriculum_note'] ?? $noteCandidate;
            } elseif ($p->section === 'identite' && ($p->payload['touche_commun'] ?? false)) {
                $toucheCommun = true;
            }
        }

        $rapports = SchoolReport::query()
            ->where('campus_id', $site->id)
            ->withCount(['photos', 'contacts'])
            ->orderBy('created_at')
            ->get();

        $photosPrivees = (int) $rapports->sum('photos_count');
        $contactsPrives = (int) $rapports->sum('contacts_count');

        $ineligibles = [];
        if ($photosPrivees > 0) {
            $ineligibles[] = 'Les photos du relevé que tu n’as pas choisies.';
        }
        if ($contactsPrives > 0) {
            $ineligibles[] = $contactsPrives.' contact(s) privé(s) de direction conservé(s) hors page publique.';
        }
        if (blank($site->signboard_phone) && $rapports->contains(fn (SchoolReport $r): bool => filled($r->evidence['numeroEnseigne'] ?? null))) {
            $ineligibles[] = 'Le numéro lu sur l’enseigne reste privé tant que l’école n’a pas dit oui.';
        }
        if (filled($site->public_phone) && ! $site->public_phone_agreed_on) {
            $ineligibles[] = 'Un numéro public sans date d’accord scolaire reste bloqué et non publié.';
        }
        if ($site->fees->isNotEmpty()) {
            $ineligibles[] = 'Les tarifs ne paraissent pas sans accord daté distinct de la direction.';
        }
        foreach ($ecartees as $p) {
            $ineligibles[] = 'Proposition écartée de la première publication (accord ou contrôle séparé requis) : '.ContenuRubrique::resume($p);
        }

        $inconnus = [];
        if ($site->latitude === null && ! $admissibles->contains(fn (CampusSectionProposal $p): bool => $p->section === 'localisation' && ($p->payload['apres']['latitude'] ?? null) !== null)) {
            $inconnus[] = 'Position GPS absente (le site paraîtra en liste uniquement, sans épingle sur la carte).';
        }
        if ($horairesCandidats === []) {
            $inconnus[] = 'Horaires inconnus (aucun horaire fictif créé).';
        }
        if (! $site->public_phone_agreed_on) {
            $inconnus[] = 'Téléphone public autorisé absent.';
        }
        if ($site->media->isEmpty() && ! $admissibles->contains('section', 'photos')) {
            $inconnus[] = 'Aucune photographie publique autorisée.';
        }

        $aInfoUtile = $cyclesCandidats !== []
            || $site->programs->isNotEmpty()
            || $horairesCandidats !== []
            || filled($noteCandidate)
            || filled($repereCandidat);

        $criteres = [
            'identite' => filled($site->institution->name) && array_key_exists((string) $site->institution->kind, SchoolReport::TYPES),
            'localite' => filled($villeCandidate),
            'info_utile' => $aInfoUtile,
            'prive_ouvert' => $site->private_status === 'ouvert',
        ];

        $sitesTouches = $toucheCommun
            ? Campus::query()->where('institution_id', $site->institution_id)->get([...explode(',', Campus::COLONNES_DU_NOM), 'publication'])
            : collect([$site]);

        return [
            'criteres' => $criteres,
            'minimum_ok' => ! in_array(false, $criteres, true),
            'propositions_admissibles' => $admissibles,
            'propositions_ecartees' => $ecartees,
            'propositions_couvertes' => $couvertes,
            'propositions_invalides' => $propositionsInvalides,
            'non_retenues' => $nonRetenues->map(fn (CampusSectionProposal $p): array => [
                'id' => $p->id,
                'section' => $p->section,
                'resume' => ContenuRubrique::resume($p),
                'revision' => $p->revision,
            ])->values()->all(),
            'ajoutes' => $ajoutes,
            'inconnus' => $inconnus,
            'ineligibles' => $ineligibles,
            'rapports' => $rapports,
            'cycles_candidats' => array_values(array_unique($cyclesCandidats)),
            'ville_candidate' => $villeCandidate,
            'repere_candidat' => $repereCandidat,
            'sites_touches' => $sitesTouches->map(fn (Campus $s): array => [
                'id' => $s->id,
                'libelle' => $s->nomEtVille($sitesTouches),
                'ville' => $s->city,
                'publication' => $s->publication->value,
            ])->values()->all(),
            'blocage_representation' => $this->representation->motifPremierePublication($site),
        ];
    }

    /**
     * Geste 1 (D1 ou circuit à deux personnes) : préparer et enregistrer la version candidate sans rien publier.
     *
     * @param  array<string,mixed>  $champs
     */
    public function preparer(User $acteur, string $siteId, array $champs): CampusPublicationProposal
    {
        $jour = ContenuRubrique::jour();
        $donnees = Validator::make($champs, [
            'source_origin' => ['required', Rule::in(array_keys(CampusPublicationProposal::ORIGINES))],
            'source_label' => ['required', 'string', 'min:3', 'max:200'],
            'source_reference' => ['nullable', 'string', 'max:500'],
            'source_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'scope_note' => ['required', 'string', 'min:3', 'max:300'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'propositions' => ['nullable', 'array'],
            'propositions.*' => ['uuid'],
        ], [
            'source_origin.required' => 'Indique l’origine de l’information.',
            'source_label.required' => 'Précise la source communicable (ex. répertoire documenté, relevé accepté).',
            'source_date.before_or_equal' => 'La date de source ne peut pas être dans le futur.',
            'scope_note.required' => 'Indique le périmètre vérifié de diffusion.',
            'reason.required' => 'Indique le motif de cette préparation.',
        ])->validate();

        return DB::transaction(function () use ($acteur, $siteId, $donnees): CampusPublicationProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('relire') || $agent->peutEnInterne('publier_sans_compte'), 403);

            $site = Campus::query()->active()->with('institution')->lockForUpdate()->findOrFail($siteId);
            abort_unless($site->publication === Publication::Brouillon, 409);

            $ids = array_values(array_unique($donnees['propositions'] ?? []));
            $diagnostic = $this->diagnostiquer($site, $ids);

            if ($diagnostic['propositions_invalides'] !== []) {
                throw ValidationException::withMessages([
                    'propositions' => 'Une demande cochée a été remplacée ou fermée depuis que tu as ouvert cette page. La liste est à jour. Relis-la, puis prépare de nouveau.',
                ]);
            }

            if (! $diagnostic['minimum_ok']) {
                throw ValidationException::withMessages([
                    'minimum' => 'Le minimum publiable n’est pas atteint : vérifie le nom, la localité et au moins un renseignement pédagogique ou pratique utile.',
                ]);
            }

            DemandeEnAttente::remplacer($diagnostic['propositions_couvertes'], $agent);
            // Remplacer toute préparation antérieure ouverte pour éviter de décider une version dépassée.
            CampusPublicationProposal::query()
                ->where('campus_id', $site->id)
                ->ouvertes()
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);

            $proposition = new CampusPublicationProposal;
            $proposition->campus_id = $site->id;
            $proposition->institution_id = $site->institution_id;
            $proposition->base_version = $site->page_version;
            $proposition->revision = 1;
            $proposition->status = 'preparee';
            $proposition->founder_exception = false;
            $proposition->author_id = $agent->id;
            $proposition->source_origin = $donnees['source_origin'];
            $proposition->source_label = trim($donnees['source_label']);
            $proposition->source_reference = filled($donnees['source_reference'] ?? null) ? trim((string) $donnees['source_reference']) : null;
            $proposition->source_date = $donnees['source_date'] ?? null;
            $proposition->scope_note = trim($donnees['scope_note']);
            $proposition->reason = trim($donnees['reason']);
            // Tout ce qui était là : une rubrique arrivée après n'a pas été lue par l'école.
            $proposition->seen_sections = [
                ...array_map(fn (array $p): array => ['id' => $p['id'], 'revision' => $p['revision'], 'kept' => true], $diagnostic['ajoutes']),
                ...array_map(fn (array $p): array => ['id' => $p['id'], 'revision' => $p['revision'], 'kept' => false], $diagnostic['non_retenues']),
            ];
            $proposition->snapshot = [
                'empreinte' => $this->confirmation->empreinte($site),
                'nom_etablissement' => $site->institution->name,
                'criteres' => $diagnostic['criteres'],
                'cycles_candidats' => $diagnostic['cycles_candidats'],
                'ville_candidate' => $diagnostic['ville_candidate'],
                'repere_candidat' => $diagnostic['repere_candidat'],
                'propositions' => $diagnostic['ajoutes'],
                'propositions_exclues' => $diagnostic['non_retenues'],
                'inconnus' => $diagnostic['inconnus'],
                'ineligibles' => $diagnostic['ineligibles'],
                'sites_touches' => $diagnostic['sites_touches'],
                'rapports_lies' => $diagnostic['rapports']->pluck('id')->all(),
            ];
            $proposition->save();
            $proposition->tracer($agent, 'preparer_publication');

            return $proposition;
        }, 3);
    }

    /**
     * Geste 2 : décider explicitement et publier la version préparée exacte.
     * En mode fondateur (D1), le même fondateur habilité (`publier_sans_compte`) peut exécuter ce second geste
     * sur une école sans représentation vérifiée ni ambiguë. Quand l'école a un compte, il le peut une fois qu'elle a dit oui
     * à cette version exacte.
     */
    public function deciderEtPublier(User $acteur, string $proposalId, int $revision, bool $modeFondateur = false): Campus
    {
        return DB::transaction(function () use ($acteur, $proposalId, $revision, $modeFondateur): Campus {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            // Le site d'abord, comme la préparation et la réponse de l'école : deux gestes croisés s'attendent, ils ne se bloquent pas.
            $site = Campus::query()->whereHas('institution')->with('institution')->lockForUpdate()
                ->findOrFail(CampusPublicationProposal::query()->findOrFail($proposalId)->campus_id);
            $proposition = CampusPublicationProposal::query()->lockForUpdate()->findOrFail($proposalId);

            // Idempotence : un double appui sur le second geste déjà appliqué ne republie pas et garde le même numéro.
            if (in_array($proposition->status, ['publiee', 'echec', 'constatee'], true)
                && $proposition->published_by === $agent->id
                && $proposition->revision - 1 === $revision
                && $site->publication === Publication::Publiee
                && $site->public_number !== null) {
                return $site;
            }

            abort_unless($site->publication === Publication::Brouillon && $site->private_status === 'ouvert', 409);
            // Un onglet resté ouvert sur une préparation dépassée : une phrase et le bouton pour la refaire, pas une page d'erreur.
            $changee = fn () => throw ValidationException::withMessages(['demande' => self::CHANGEE]);
            if ($proposition->status === 'remplacee') {
                $changee();
            }
            if ($proposition->status === 'refusee' && $proposition->assistee()) {
                throw ValidationException::withMessages(['demande' => $proposition->accordRetire() === null ? self::REFUSEE : self::ACCORD_RETIRE]);
            }
            abort_unless(in_array($proposition->status, CampusPublicationProposal::OUVERTES, true) && $proposition->revision === $revision, 409);
            DesaccordOuvert::exiger($site);
            $depassee = $proposition->assistee() && $this->confirmation->depassee($proposition, $site);
            if (! $depassee && $proposition->base_version !== $site->page_version) {
                $changee();
            }

            $droits = $this->droits($agent, $proposition, $site, $depassee);
            $memeAuteur = $proposition->author_id === $agent->id;
            abort_unless($modeFondateur || $memeAuteur ? $droits['peutPublierFondateur'] : $droits['decision'] && $droits['publication'], 403);
            if ($modeFondateur && $blocage = $this->representation->motifPremierePublication($site)) {
                throw ValidationException::withMessages(['representation' => $blocage]);
            }
            $qui = QuiAgit::premiere($proposition, $agent, $droits);
            if (! in_array($qui->geste, QuiAgit::PUBLIENT, true)) {
                throw ValidationException::withMessages(['representation' => match ($qui->geste) {
                    'preparer' => FaireConfirmerPage::CHANGEE,
                    'envoyer' => VerifierRepresentationSite::RELECTURE,
                    default => $qui->attend ?? VerifierRepresentationSite::RELECTURE,
                }]);
            }
            $parEcole = $qui->geste === 'publier_apres_ecole';
            $proposition->founder_exception = $modeFondateur || $qui->geste === 'publier_seul';

            // Re-vérifier les propositions de rubriques incluses dans le cliché préparé.
            $incluses = $proposition->snapshot['propositions'] ?? [];
            foreach ($incluses as $entree) {
                $rubriqueProp = CampusSectionProposal::query()
                    ->where('campus_id', $site->id)
                    ->whereNull('membership_id')
                    ->lockForUpdate()
                    ->findOrFail($entree['id']);

                if (! (
                    in_array($rubriqueProp->section, self::RUBRIQUES_ADMISSIBLES, true)
                    && $rubriqueProp->operation === 'enregistrer'
                    && in_array($rubriqueProp->status, ['envoyee', 'acceptee'], true)
                    && $rubriqueProp->revision === (int) $entree['revision']
                    && $rubriqueProp->base_version === $site->page_version
                )) {
                    $changee();
                }

                if ($parEcole) {
                    // L'école a lu cette rubrique dans la page, et a dit oui : elle est la deuxième personne.
                    $rubriqueProp->forceFill($proposition->only(['confirmation_due_at', 'confirmed_by', 'membership_id', 'membership_revision', 'function_revision']));
                } elseif ($rubriqueProp->author_id === $agent->id) {
                    abort_unless($proposition->founder_exception, 403);
                    if (PhotoRetiree::revient($rubriqueProp, $site)) {
                        throw ValidationException::withMessages(['demande' => PhotoRetiree::A_DEUX]);
                    }
                    $rubriqueProp->founder_exception = true;
                }

                $this->contenu->appliquer($rubriqueProp, $site, $agent);
                $site->save();
                $rubriqueProp->decided_by ??= $agent->id;
                $rubriqueProp->decided_at ??= now();
                $rubriqueProp->published_by = $agent->id;
                $rubriqueProp->published_at = now();
                $rubriqueProp->status = 'diffusee';
                $rubriqueProp->revision++;
                $this->element->noterPublication($rubriqueProp, $site);
                $rubriqueProp->tracer($agent, $proposition->founder_exception ? 'publier_fondateur' : 'publier');
            }

            // Vérifier de nouveau le minimum publiable après application des rubriques candidates.
            $site->refresh();
            $site->loadMissing(['institution', 'cycles' => fn ($q) => $q->actifs(), 'programs' => fn ($q) => $q->actifs()]);
            $aInfoUtile = $site->cycles->isNotEmpty()
                || $site->programs->isNotEmpty()
                || ($site->shifts ?? []) !== []
                || filled($site->curriculum_note)
                || filled($site->landmark);
            abort_unless(filled($site->institution->name) && filled($site->city) && $aInfoUtile, 409);

            $this->mettreEnLigne($site);
            $site->origin ??= $proposition->source_origin === 'relais' ? 'relais' : 'administration';
            $site->profile_source = $proposition->source_origin;
            if ($proposition->source_date !== null) {
                $site->profile_declared_on = $proposition->source_date->toDateString();
            }
            $site->save();

            $instant = now();
            $proposition->decided_by = $agent->id;
            $proposition->decided_at = $instant;
            $proposition->published_by = $agent->id;
            $proposition->published_at = $instant;
            $proposition->status = 'publiee';
            $proposition->snapshot = array_merge($proposition->snapshot ?? [], [
                'published_page_version' => $site->page_version,
                'public_number' => $site->public_number,
            ]);
            $proposition->revision++;
            $proposition->save();
            $proposition->tracer($agent, $proposition->founder_exception ? 'decider_publication_fondateur' : 'decider_publication');

            DB::table('publication_decisions')->insert([
                'campus_id' => $site->id,
                'actor_id' => $agent->id,
                'action' => $proposition->founder_exception ? 'publier_fondateur' : 'publier_premiere',
                'reason' => encrypt($proposition->reason),
                'private_snapshot' => encrypt([
                    'proposal_id' => $proposition->id,
                    'source_origin' => $proposition->source_origin,
                    'source_label' => $proposition->source_label,
                    'source_date' => $proposition->source_date?->toDateString(),
                    'scope_note' => $proposition->scope_note,
                    'public_number' => $site->public_number,
                ]),
                'version' => $site->page_version,
                'created_at' => $instant,
            ]);

            return $site;
        }, 3);
    }

    /**
     * Ce que `QuiAgit::premiere()` doit savoir : l'écran et l'action le demandent ici, pour ne jamais se contredire.
     *
     * @return array<string, mixed>
     */
    public function droits(User $acteur, CampusPublicationProposal $proposition, Campus $site, bool $depassee): array
    {
        return ['aDeux' => ChangerPublication::retireeSurDemande($site), 'depassee' => $depassee || ($proposition->status === 'confirmee' && ! $this->confirmation->ouiValable($proposition, $site))]
            + QuiAgit::droits($acteur->gestesInternes()) + $this->representation->parSite(Campus::query()->getModel()->newCollection([$site]))[$site->id];
    }

    /** Ne jamais exposer un numéro non autorisé lors d'une première publication. */
    private function mettreEnLigne(Campus $site): void
    {
        if (filled($site->public_phone) && ! $site->public_phone_agreed_on) {
            $site->public_phone = null;
        }
        $this->adresses->handle($site);
        $site->publication = Publication::Publiee;
        $site->page_version++;
    }

    /**
     * La page telle qu'elle paraîtrait. Le même code que la publication l'écrit, puis tout est annulé : l'école ne lit pas
     * une imitation. Les photos proposées ne sont pas copiées ; elles se montrent à part.
     *
     * @template T
     *
     * @param  callable(Campus): T  $rendre  Appelé pendant que la page existe : tout ce qu'il lit doit l'être ici.
     * @return T
     */
    public function lireCommeUneFamille(CampusPublicationProposal $proposition, callable $rendre): mixed
    {
        DB::beginTransaction();
        try {
            $site = Campus::query()->with('institution')->lockForUpdate()->findOrFail($proposition->campus_id);
            $agent = User::query()->findOrFail($proposition->author_id);
            foreach ($this->confirmation->retenues($proposition)->reject(fn (CampusSectionProposal $p): bool => $p->section === 'photos') as $rubrique) {
                $this->contenu->appliquer($rubrique, $site, $agent);
                $site->save();
            }
            $this->mettreEnLigne($site);
            $site->save();

            return $rendre(Campus::query()->with([
                'institution.media' => fn ($q) => $q->actifs(), 'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
                'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'), 'programs' => fn ($q) => $q->actifs()->orderBy('title'), 'fees' => fn ($q) => $q->actifs(),
            ])->findOrFail($site->id));
        } finally {
            DB::rollBack();
        }
    }
}
