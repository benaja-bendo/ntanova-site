<?php

namespace App\Actions\Ecoles;

use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\RefusRecus;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Collection as Modeles;
use Illuminate\Support\Collection;

/**
 * L'accueil d'une école : ce qui attend sa réponse, puis ce qui manque aux familles, puis ses lieux et ses outils.
 * Le geste prioritaire se choisit ici, et nulle part ailleurs.
 *
 * @phpstan-type Geste array{genre:string, etiquette:string, titre:string, phrase:string, motif:?string, bouton:string, adresse:string, lieu:?Campus, peut:bool}
 */
final class AccueilEcole
{
    /**
     * Du plus bloquant au moins pressé.
     * - page : tant que l'école n'a pas répondu, les familles ne voient rien d'elle ;
     * - correction, accord : NTanova a tout préparé, un oui ou un non suffit, et l'échéance court ;
     * - précision : l'école a demandé un changement, il attend un renseignement qu'elle seule possède ;
     * - question : une personne attend une réponse ;
     * - refus : plus personne n'attend. Rien ne permet de l'écarter : placé plus haut, il cacherait les questions.
     */
    private const ORDRE = ['page', 'correction', 'accord', 'precision', 'question', 'refus'];

    /** Au-delà, une liste de manques décourage au lieu d'aider. */
    private const MANQUES = 3;

    public function __construct(
        private FaireConfirmerPage $confirmation,
        private ProposerRubrique $proposer,
        private ElementRubrique $element,
        private RefusRecus $refus,
        private RubriquesDuDossier $rubriques,
        private PresenterSite $presenter,
        private ConfirmerFiche $fiche,
        private PerimetreScolaire $perimetre,
    ) {}

    /** @return array<string, mixed> */
    public function pour(User $compte, SchoolMembership $mandat): array
    {
        $sites = Campus::query()->visiblesPar($compte, $mandat)->avecVignette()->with('institution')
            ->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('label')->orderBy('id')->get();
        $modifiables = $this->ouverts($compte, $mandat, PermissionEcole::ProposerSite);
        $pagesProposees = $sites->whereIn('id', $modifiables)->where('publication', Publication::Brouillon)
            ->mapWithKeys(fn (Campus $site): array => [$site->id => $this->confirmation->pourEcole($compte, $mandat, $site->id)[1] ?? null])->filter();
        $peutQuestions = SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions, $mandat)->exists();
        $accords = collect(RubriquePublique::cases())
            ->mapWithKeys(fn (RubriquePublique $section): array => [$section->value => $this->ouverts($compte, $mandat, $section->permission())]);

        $gestes = collect([
            ...$this->pages($compte, $mandat, $sites, $pagesProposees),
            ...$this->corrections($compte, $mandat, $sites->filter($this->enLigne(...))->whereIn('id', $modifiables)),
            ...$this->accords($mandat, $sites, $accords),
            ...$this->precisions($compte, $mandat, $sites->whereIn('id', $modifiables)),
            ...($peutQuestions ? $this->questions($mandat, $sites) : []),
            ...$this->refusees($mandat, $sites, $modifiables, $accords),
        ])->sortBy(fn (array $geste): int => (int) array_search($geste['genre'], self::ORDRE, true))->values();
        // Ce que cette personne ne peut pas trancher ne lui est jamais présenté comme sa tâche.
        $prioritaire = $gestes->first(fn (array $geste): bool => $geste['peut']);

        return [
            'mandat' => $mandat,
            'sites' => $sites,
            'enLigne' => $sites->filter($this->enLigne(...))->pluck('id'),
            'modifiables' => $modifiables,
            'pagesProposees' => $pagesProposees,
            'prioritaire' => $prioritaire,
            'ensuite' => $gestes->reject(fn (array $geste): bool => $geste === $prioritaire)->values(),
            'manques' => $this->manques($mandat, $sites, $modifiables, $accords),
            'accords' => $accords,
            'precisions' => $sites->mapWithKeys(fn (Campus $site): array => [$site->id => $this->nombreDePrecisions($site)]),
            'suivis' => $sites->mapWithKeys(fn (Campus $site): array => [$site->id => $this->nombreDeSuivis($site)]),
            'affiches' => $sites->mapWithKeys(fn (Campus $site): array => [$site->id => $this->fiche->affiche($site)]),
            'directeur' => $mandat->role === RoleEcole::Directeur,
            'peutQuestions' => $peutQuestions,
            'questions' => $peutQuestions ? SchoolEnquiry::query()->pourDirection($mandat)->aTraiterParEcole()->count() : 0,
            'questionsNonLues' => $peutQuestions ? SchoolEnquiry::query()->pourDirection($mandat)->nonLusPourEcole()->count() : 0,
            'difficultes' => $mandat->role === RoleEcole::Directeur ? AccessCase::query()->pourDirection($mandat)->count() : 0,
            'sitesScolaires' => $this->perimetre->sites($compte, $mandat),
            'sitesArchives' => Campus::query()->visiblesPar($compte, $mandat, PermissionEcole::GererArchives)
                ->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('label')->get(),
        ];
    }

    private function enLigne(Campus $site): bool
    {
        return $site->publication === Publication::Publiee && $site->public_number !== null;
    }

    /** @return list<string> */
    private function ouverts(User $compte, SchoolMembership $mandat, PermissionEcole $geste): array
    {
        return array_values(Campus::query()->visiblesPar($compte, $mandat, $geste)->pluck('id')->all());
    }

    /** @return Geste */
    private function geste(string $genre, string $etiquette, string $titre, string $phrase, string $bouton, string $adresse, ?Campus $lieu, ?string $motif = null, bool $peut = true): array
    {
        return ['motif' => filled($motif) ? $motif : null] + compact('genre', 'etiquette', 'titre', 'phrase', 'bouton', 'adresse', 'lieu', 'peut');
    }

    /**
     * @param  Modeles<int, Campus>  $sites
     * @param  Collection<string, CampusPublicationProposal>  $proposees
     * @return list<Geste>
     */
    private function pages(User $compte, SchoolMembership $mandat, Modeles $sites, Collection $proposees): array
    {
        $gestes = [];
        foreach ($sites->whereIn('id', $proposees->keys()) as $site) {
            $page = $proposees[$site->id];
            if ($page->status !== 'a_confirmer' || ! $page->confirmation_due_at?->isFuture() || $this->confirmation->depassee($page, $site)) {
                continue;
            }
            $peut = $this->confirmation->peutRepondre($compte, $page, $site, $mandat);
            $gestes[] = $this->geste('page', 'À confirmer', $peut ? 'Votre page est prête à lire' : 'Votre page attend la réponse de la direction',
                'NTanova a préparé la page de votre école. Les familles ne la verront pas avant votre réponse.',
                'Lire votre page et répondre', AdressesEcole::maPage($site, $mandat), $site, peut: $peut);
        }

        return $gestes;
    }

    /**
     * @param  Modeles<int, Campus>  $sites
     * @return list<Geste>
     */
    private function corrections(User $compte, SchoolMembership $mandat, Modeles $sites): array
    {
        $gestes = [];
        foreach ($sites as $site) {
            $rubriques = CampusSectionProposal::query()->where('campus_id', $site->id)->where('status', 'a_confirmer')->get();
            // Le nom, le logo et le mot de la direction valent pour toute l'école : sa direction répond.
            [$communes, $propres] = $rubriques->partition($this->element->estCommun(...));
            $peutCommun = $communes->isNotEmpty() && $this->proposer->peutCommun($compte, $site, $mandat);
            $siennes = $propres->count() + ($peutCommun ? $communes->count() : 0)
                + ProgramProposal::query()->where('campus_id', $site->id)->where('status', 'a_confirmer')->count();
            $adresse = AdressesEcole::maPage($site, $mandat).'#a-confirmer';
            if ($siennes > 0) {
                $gestes[] = $this->geste('correction', 'À confirmer',
                    $siennes === 1 ? 'Une correction attend votre accord' : $siennes.' corrections attendent votre accord',
                    'NTanova a préparé '.($siennes === 1 ? 'une correction' : 'des corrections').' pour votre page. Rien ne change sans votre accord.',
                    $siennes === 1 ? 'Lire la correction et répondre' : 'Lire les '.$siennes.' corrections et répondre', $adresse, $site);
            }
            if ($communes->isNotEmpty() && ! $peutCommun) {
                $gestes[] = $this->geste('correction', 'À confirmer', Enseignement::nombre($communes->count(), 'correction attend', 'corrections attendent').' la réponse de la direction',
                    'Elle touche toute l’école.', 'Lire', $adresse, $site, peut: false);
            }
        }

        return $gestes;
    }

    /**
     * Ces accords suivent un autre droit que les rubriques : seule la personne qui peut les donner les confirme.
     *
     * @param  Modeles<int, Campus>  $sites
     * @param  Collection<string, list<string>>  $ouverts
     * @return list<Geste>
     */
    private function accords(SchoolMembership $mandat, Modeles $sites, Collection $ouverts): array
    {
        $gestes = [];
        foreach (RubriquePublique::cases() as $section) {
            $lieux = $sites->filter($this->enLigne(...))->whereIn('id', $ouverts[$section->value]);
            $attendus = PublicationAgreement::query()->aConfirmer()->where('section', $section)->whereIn('campus_id', $lieux->modelKeys())->orderBy('edition')->get()
                ->filter(fn (PublicationAgreement $accord): bool => $accord->attendEcole())->unique('campus_id');
            foreach ($attendus as $accord) {
                $site = $lieux->find($accord->campus_id);
                $gestes[] = $this->geste('accord', 'À confirmer', $section->titre().' : un accord à relire',
                    'NTanova a noté un accord donné avant l’ouverture de votre compte. Relisez-le, puis confirmez-le ou retirez-le.',
                    'Lire l’accord et répondre', AdressesEcole::accords($site, $section, $mandat).'#a-confirmer', $site);
            }
        }

        return $gestes;
    }

    /**
     * @param  Modeles<int, Campus>  $sites
     * @return list<Geste>
     */
    private function precisions(User $compte, SchoolMembership $mandat, Modeles $sites): array
    {
        $gestes = [];
        foreach ($sites as $site) {
            $demandes = collect([CampusSectionProposal::class, ProgramProposal::class, PageProposal::class])
                ->flatMap(fn (string $modele) => $modele::query()->where('campus_id', $site->id)->where('status', 'precision')->whereNotNull('membership_id')->get())
                ->sortBy('updated_at');
            foreach ($demandes as $item) {
                $gestes[] = $this->geste('precision', 'Précision demandée', 'NTanova a une question sur « '.$this->nom($item).' »',
                    'Votre changement attend votre réponse.', 'Répondre à NTanova', $this->adresse($item, $site, $mandat), $site,
                    collect($item->dialogue)->where('geste', 'preciser')->last()['texte'] ?? null,
                    ! $item instanceof CampusSectionProposal || ! $this->element->estCommun($item) || $this->proposer->peutCommun($compte, $site, $mandat));
            }
        }

        return $gestes;
    }

    /**
     * @param  Modeles<int, Campus>  $sites
     * @return list<Geste>
     */
    private function questions(SchoolMembership $mandat, Modeles $sites): array
    {
        $attendues = SchoolEnquiry::query()->pourDirection($mandat)->aTraiterParEcole()->with('campus')->orderBy('consented_at')->orderBy('id')->get(['id', 'campus_id', 'institution_id', 'consented_at']);

        return array_values($attendues->groupBy('campus_id')->map(function (Collection $questions) use ($mandat, $sites): array {
            $premiere = $questions->first();
            $site = $sites->find($premiere->campus_id) ?? $premiere->campus;
            $seule = $questions->count() === 1;
            $date = Enseignement::date($premiere->consented_at);

            return $this->geste('question', 'Question reçue',
                $seule ? 'Une question attend votre réponse' : $questions->count().' questions attendent votre réponse',
                $seule ? 'Elle vous a été envoyée le '.$date.'.' : 'La plus ancienne date du '.$date.'.',
                $seule ? 'Lire et répondre' : 'Lire les questions',
                $seule ? AdressesEcole::question($mandat, $premiere, $site) : AdressesEcole::questions($mandat, $site), $site);
        })->all());
    }

    /**
     * @param  Modeles<int, Campus>  $sites
     * @param  list<string>  $modifiables
     * @param  Collection<string, list<string>>  $accords
     * @return list<Geste>
     */
    private function refusees(SchoolMembership $mandat, Modeles $sites, array $modifiables, Collection $accords): array
    {
        $gestes = [];
        foreach ($sites as $site) {
            foreach ($this->refus->pour($site, $mandat) as $cle => $dernier) {
                $item = $dernier['item'];
                if (! in_array($site->id, $item instanceof PublicationAgreement ? $accords[$item->section->value] : $modifiables, true)) {
                    continue;
                }
                $gestes[] = ['le' => $dernier['le'], 'geste' => $this->geste('refus', 'Demande refusée', $this->nom($item).' : votre demande n’a pas été acceptée',
                    'NTanova n’a pas publié ce changement. Vous pouvez en envoyer un autre.', 'Revoir ma demande', $dernier['url'] ?? $this->adresse($item, $site, $mandat), $site, $dernier['motif'],
                    // Une fois lue, une réponse n'est plus une tâche : elle reste plus bas.
                    $dernier['le']->gte(now()->subDays(CampusSectionProposal::JOURS_A_LIRE)))];
            }
        }

        return array_column(collect($gestes)->sortByDesc('le')->all(), 'geste');
    }

    private function nom(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): string
    {
        return match (true) {
            $item instanceof CampusSectionProposal => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
            $item instanceof ProgramProposal => 'Formations et groupes',
            $item instanceof PageProposal => 'Horaires',
            default => $item->section->titre(),
        };
    }

    /** L'écran où l'école lit le suivi de sa demande et y répond. */
    private function adresse(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, Campus $site, SchoolMembership $mandat): string
    {
        return match (true) {
            $item instanceof ProgramProposal => AdressesEcole::formations($site, $mandat).'#suivi',
            $item instanceof PageProposal => route('horaires.fiche', [$mandat, $site]),
            $item instanceof PublicationAgreement => AdressesEcole::accords($site, $item->section, $mandat),
            array_key_exists($item->section, CampusSectionProposal::RUBRIQUES) => AdressesEcole::rubrique($site, $item->section, $mandat).'#suivi',
            default => AdressesEcole::maPage($site, $mandat),
        };
    }

    /**
     * Ce que les familles cherchent d'abord et ne trouvent pas : seulement ce que cette personne a le droit d'ajouter,
     * et rien de ce qui est déjà envoyé.
     *
     * @param  Modeles<int, Campus>  $sites
     * @param  list<string>  $modifiables
     * @param  Collection<string, list<string>>  $accords
     * @return list<array{cle:string, bouton:string, adresse:string, lieu:Campus}>
     */
    private function manques(SchoolMembership $mandat, Modeles $sites, array $modifiables, Collection $accords): array
    {
        $manques = [];
        foreach ($sites->filter($this->enLigne(...)) as $site) {
            $enCours = $this->rubriques->chezEcole($site);
            foreach ($this->rubriques->absents($site, $this->presenter->handle($site, [])) as $cle) {
                [, $bouton, $rubrique] = RubriquesDuDossier::MANQUES[$cle];
                $accord = RubriquePublique::tryFrom($rubrique);
                // Un numéro retiré en urgence laisse un manque : seul un numéro déjà donné le comble.
                $envoye = $rubrique === RubriquePublique::Telephone->value
                    ? PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $rubrique)->whereIn('status', PublicationAgreement::EN_ATTENTE)->exists() : isset($enCours[$rubrique]);
                if ($envoye || ! in_array($site->id, $accord ? $accords[$accord->value] : $modifiables, true)) {
                    continue;
                }
                $manques[] = ['cle' => $cle, 'bouton' => $bouton, 'lieu' => $site,
                    'adresse' => $accord ? AdressesEcole::accords($site, $accord, $mandat) : AdressesEcole::rubrique($site, $rubrique, $mandat)];
                if (count($manques) === self::MANQUES) {
                    return $manques;
                }
            }
        }

        return $manques;
    }

    private function nombreDePrecisions(Campus $site): int
    {
        return CampusSectionProposal::query()->pourEcole()->where('campus_id', $site->id)->where('status', 'precision')->count()
            + ProgramProposal::query()->pourEcole()->where('campus_id', $site->id)->where('status', 'precision')->count()
            + PageProposal::query()->where('campus_id', $site->id)->where('status', 'precision')->count();
    }

    private function nombreDeSuivis(Campus $site): int
    {
        return CampusSectionProposal::query()->pourEcole()->where('campus_id', $site->id)->whereIn('status', array_diff([...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER], ['a_confirmer']))->count()
            + ProgramProposal::query()->pourEcole()->where('campus_id', $site->id)->whereIn('status', array_diff([...ProgramProposal::EN_COURS, ...ProgramProposal::A_VERIFIER], ['a_confirmer']))->count()
            + PageProposal::query()->where('campus_id', $site->id)->whereIn('status', PageProposal::OUVERTES)->count()
            + PublicationAgreement::query()->where('campus_id', $site->id)->whereIn('status', [...PublicationAgreement::EN_ATTENTE, 'diffuse', 'echec'])->whereNull('closed_at')
                ->whereNotIn('id', PublicationAgreement::query()->aConfirmer()->select('id'))->count();
    }
}
