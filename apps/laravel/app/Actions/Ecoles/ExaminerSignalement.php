<?php

namespace App\Actions\Ecoles;

use App\Actions\Formations\ContenuFormation;
use App\Actions\Pages\AttribuerAdressePublique;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Relais\GainDuReleve;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\Institution;
use App\Models\ProgramProposal;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\Motif;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @phpstan-import-type Releve from LireReleve */
class ExaminerSignalement
{
    public function __construct(
        private LireReleve $lire,
        private RapprocherReleve $rapprocher,
        private ProposerRubrique $proposer,
        private ReconnaitreEcole $reconnaitre,
        private GainDuReleve $gain,
        private AttribuerAdressePublique $adresser = new AttribuerAdressePublique,
    ) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, string $id, array $champs, bool $interne): SchoolReport
    {
        try {
            return DB::transaction(function () use ($acteur, $id, $champs, $interne): SchoolReport {
                $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
                $item = SchoolReport::query()->lockForUpdate()->findOrFail($id);
                $geste = $champs['geste'];
                if ($interne) {
                    abort_unless($acteur->peutEnInterne('decider'), 403);
                    abort_if($item->author_id === $acteur->id && $item->origin !== 'administration', 403);
                } else {
                    abort_unless($item->author_id === $acteur->id, 404);
                    abort_if($item->origin === 'relais' && ! $acteur->estRelais(), 403);
                }
                abort_unless(in_array($item->status, ['soumis', 'precision', 'examen'], true) && $item->revision === (int) $champs['revision'], 409);

                $suivant = match (true) {
                    ! $interne && $geste === 'retirer' => 'retire',
                    ! $interne && $geste === 'repondre' && $item->status === 'precision' => 'soumis',
                    $interne && $geste === 'preciser' => 'precision',
                    $interne && $geste === 'refuser' => 'refuse',
                    $interne && $geste === 'examen' => 'examen',
                    $interne && in_array($geste, ['creer', 'ajouter', 'rattacher'], true) => 'rattache',
                    default => abort(409),
                };
                // Une réponse à la personne : la même règle que pour une demande d'école.
                if ($interne && in_array($geste, ['preciser', 'refuser'], true)) {
                    $champs['message'] = Motif::pour($geste, $champs);
                } elseif ($interne && $geste === 'examen') {
                    $champs['message'] = Motif::lire($champs['message'] ?? null, 'Ton explication');
                }
                $item->status = $suivant;
                if ($suivant === 'rattache') {
                    $site = $this->identifier($acteur, $item, $champs);
                    if ($item->origin === 'relais') {
                        $this->gain->crediter($acteur, $item, $this->lire->handle($item), $geste === 'rattacher' ? $site : null, $champs);
                    }
                    $item->campus_id = $site->id;
                }
                $item->dialogue = [...$item->dialogue, ['action' => $geste, 'texte' => $champs['message'] ?? '', 'le' => now()->toIso8601String()]];
                $item->revision++;
                $item->save();
                activity('ecoles')->causedBy($acteur)->performedOn($item)->event($geste)
                    ->withProperties(['revision' => $item->revision, 'site' => $item->campus_id])->log('Examen du signalement');
                if ($geste === 'rattacher' && filled($champs['photo'] ?? null)) {
                    $this->proposerPhoto($acteur, $item, $champs);
                }

                return $item;
            });
        } catch (UniqueConstraintViolationException $erreur) {
            if (! str_contains($erreur->getMessage(), 'campuses_registration_key_unique')) {
                throw $erreur;
            }
            throw ValidationException::withMessages(['site' => 'Un site identique vient d’être créé. Compare les fiches avant tout rattachement.']);
        }
    }

    /** La photo choisie devant la comparaison suit le circuit de toutes les photos : une demande à relire, rien en ligne.
     * @param  array<string,mixed>  $champs
     */
    private function proposerPhoto(User $acteur, SchoolReport $item, array $champs): void
    {
        $site = Campus::query()->findOrFail($item->campus_id);
        if (! $this->proposer->photosPourPageSansPhoto($item, $site)['choix']->contains('id', $champs['photo'])) {
            throw ValidationException::withMessages(['photo' => 'Cette photo ne peut plus être proposée ici : relis le choix.']);
        }
        try {
            $this->proposer->photoDuReleve($acteur, $site->id, $champs['photo'], ['kind' => 'cover', 'controle_personnes' => $champs['controle_personnes'] ?? null]);
        } catch (ValidationException $erreur) {
            throw ValidationException::withMessages(['photo' => $erreur->validator->errors()->first()]);
        }
    }

    /** @param array<string,mixed> $champs */
    private function identifier(User $acteur, SchoolReport $item, array $champs): Campus
    {
        if (! ($champs['compare'] ?? false)) {
            throw ValidationException::withMessages(['compare' => 'Compare les sites avant de décider.']);
        }
        $lu = $item->origin === 'relais' ? $this->lire->handle($item) : null;
        if ($champs['geste'] === 'rattacher') {
            // Le lieu d'abord, son école ensuite : déplacé pendant l'attente du verrou, il ne serait plus trouvé par les deux à la fois.
            $site = Campus::query()->lockForUpdate()->findOrFail($champs['site']);
            abort_if($site->institution === null, 404);
            if ($lu) {
                $this->rapprocher->demander($acteur, $item, $lu, $site, $champs['choix'] ?? [], $champs['version_fiche'] ?? null);
                $this->demanderFormations($acteur, $lu, $site);
            }

            return $site;
        }

        $proches = $this->reconnaitre->exiger([
            'nom' => (string) ($champs['nom'] ?? $item->school_name), 'ville' => $champs['ville'], 'quartier' => $champs['quartier'] ?? null, 'libelle' => $champs['libelle'] ?? null,
            'position' => isset($champs['latitude'], $champs['longitude']) ? ['latitude' => (float) $champs['latitude'], 'longitude' => (float) $champs['longitude']] : null,
            'numeros' => $lu ? ReconnaitreEcole::numeros($item) : [],
            'ecole' => $champs['geste'] === 'ajouter' ? Institution::query()->findOrFail($champs['ecole']) : null,
        ], $champs);
        $sigle = Str::squish($champs['sigle'] ?? '') ?: null;
        $ecole = $champs['geste'] === 'ajouter' ? Institution::query()->lockForUpdate()->findOrFail($champs['ecole'])
            : Institution::create(['name' => $champs['nom'], 'kind' => $champs['type']] + ($lu ? ['acronym' => $sigle] : []));
        if (($ecole->memberships()->whereNull('campus_id')->whereNull('revoked_at')->exists()
            || $ecole->titres()->whereNull('campus_id')->whereNull('revoked_at')->exists()) && ! ($champs['portee'] ?? false)) {
            throw ValidationException::withMessages(['portee' => 'Vérifie les droits existants sur tout l’établissement avant l’ajout.']);
        }
        $site = new Campus;
        $site->institution_id = $ecole->id;
        $site->label = $champs['libelle'] ?? null;
        $site->city = $champs['ville'];
        $site->district = $champs['quartier'] ?? null;
        $site->registration_key = ReconnaitreEcole::cle($ecole->name, $site->city, $site->district, $site->label);
        $site->publication = Publication::Publiee;
        if ($lu) {
            $this->reporter($site, $lu, $champs);
        } else {
            $site->landmark = Str::squish($champs['repere'] ?? '') ?: null;
        }
        $site->setRelation('institution', $ecole);
        $this->adresser->handle($site);
        $site->save();
        $this->reconnaitre->tracer($acteur, $site, $proches, (string) ($champs['raison'] ?? ''));
        if ($lu) {
            foreach (array_unique($champs['cycles'] ?? []) as $cycle) {
                $niveau = new CampusCycle;
                $niveau->forceFill(['campus_id' => $site->id, 'cycle' => $cycle])->save();
            }
            if ($sigle !== null && $sigle !== $ecole->acronym) {
                // Le sigle est commun à tous les sites, dont certains sont peut-être en ligne : il se relit avant d'y paraître.
                $this->proposer->enregistrer($acteur, $site->id, 'identite', null, ['acronym' => $sigle]
                    + RapprocherReleve::provenance($item, $lu), surPlace: true);
            }
            $this->demanderFormations($acteur, $lu, $site);
        }

        return $site;
    }

    /**
     * Le brouillon reçoit ce que la personne a vérifié à l'écran. Le numéro lu sur l'enseigne n'y entre pas :
     * il reste avec le relevé tant que l'école n'a pas dit oui.
     *
     * @param  Releve  $lu
     * @param  array<string,mixed>  $champs
     */
    private function reporter(Campus $site, array $lu, array $champs): void
    {
        $site->origin = 'relais';
        $site->landmark = Str::squish($champs['repere'] ?? '') ?: null;
        $jour = $champs['visite'] ?? null;
        if ($jour !== null) {
            // Le jour vérifié à l'écran ; l'heure exacte seulement si c'est encore celui du relevé.
            $site->surveyed_at = Carbon::instance($lu['visite']?->timezone('Africa/Brazzaville')->toDateString() === $jour
                ? $lu['visite'] : CarbonImmutable::parse($jour.' 12:00', 'Africa/Brazzaville')->utc());
        }
        if (isset($champs['latitude'], $champs['longitude'])) {
            $position = array_map(fn (mixed $degres): float => round((float) $degres, 6), [$champs['latitude'], $champs['longitude']]);
            $intacte = $lu['position'] !== null && $position === [round($lu['position']['latitude'], 6), round($lu['position']['longitude'], 6)];
            [$site->latitude, $site->longitude] = $position;
            $site->position_source = $intacte ? 'relais' : 'carte_en_ligne';
            $site->located_at = $intacte ? ($lu['visite'] ?? $lu['pris_le'] ?? now()) : now();
        }
        $faits = [];
        foreach (array_intersect_key($lu['equipements'], array_flip($champs['equipements'] ?? [])) as $cle => $etat) {
            $faits[] = ['key' => $cle, 'label' => ContenuRubrique::EQUIPEMENTS[$cle], 'value' => $etat, 'source' => 'terrain', 'observed_on' => $jour ?? $lu['jour'], 'note' => null];
        }
        $site->facts = $faits;
    }

    /** Une formation lue sur un panneau reste à confirmer : une question privée par site, jamais une formation publiée.
     * @param  Releve  $lu
     */
    private function demanderFormations(User $acteur, array $lu, Campus $site): void
    {
        $connues = $site->programs()->actifs()->pluck('title')->map(TexteRecherche::normaliser(...))->all();
        $vues = array_filter($lu['formations'], fn (array $vue): bool => ! in_array(TexteRecherche::normaliser($vue['titre']), $connues, true));
        if ($vues === [] || ! $site->isActive() || ProgramProposal::query()->where('campus_id', $site->id)->whereNull(['program_id', 'session_code'])
            ->where('missing', 'offre')->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS])->exists()) {
            return;
        }
        $question = new ProgramProposal;
        $question->forceFill([
            'request_id' => Str::uuid()->toString(), 'campus_id' => $site->id, 'institution_id' => $site->institution_id, 'operation' => 'creer',
            'author_id' => $acteur->id, 'base_version' => $site->refresh()->page_version, 'missing' => 'offre', 'status' => 'preparee',
            'evidence' => ['origine' => 'signalement', 'question' => 'Formations vues sur place, à confirmer avec l’école : '.implode(' ; ', array_column($vues, 'texte')).'.'],
            'follow_up_on' => ContenuFormation::jour(),
        ])->save();
        $question->tracer($acteur, 'preparer');
    }
}
