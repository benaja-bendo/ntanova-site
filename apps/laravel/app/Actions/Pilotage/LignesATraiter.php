<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ElementFormation;
use App\Actions\Messages\Formulaire;
use App\Actions\Messages\MotsDesMessages;
use App\Actions\Messages\Traiter;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\LigneATraiter;
use App\Support\Demandes\MotsDEtat;
use App\Support\Demandes\QuiAgit;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Met en mots les demandes d'une page de la liste : une lecture par source présente, jamais une par ligne.
 * Assez pour comprendre sans ouvrir : un nom, un lieu, les premiers mots. Aucun contact, aucune personne citée, aucune comparaison.
 */
final class LignesATraiter
{
    /** Les noms de remplacement : ils ne disent ni l'école, ni la personne. */
    public const SANS_NOM = ['Message reçu', 'École à reconnaître', 'Aide à un compte', 'Candidature de relais', 'École supprimée'];

    private const MOTS = 70;

    public function __construct(private VerifierRepresentationSite $representation, private FaireConfirmerPage $confirmation) {}

    /**
     * @param  Collection<int,\stdClass>  $references  Source, identifiant et date, dans l'ordre voulu.
     * @param  list<string>  $gestes
     * @return list<LigneATraiter>
     */
    public function charger(Collection $references, User $acteur, array $gestes): array
    {
        $demandes = [];
        foreach ($references->groupBy('source') as $source => $groupe) {
            foreach ($this->lire((string) $source, $groupe->pluck('id')->all()) as $item) {
                $demandes[$source.'.'.$item->getKey()] = $item;
            }
        }
        // La suite dépend de qui représente l'école, et d'un désaccord ouvert : une lecture pour toutes.
        $ecrites = array_filter($demandes, fn (Model $item): bool => $item instanceof CampusPublicationProposal || $item instanceof CampusSectionProposal
            || $item instanceof ProgramProposal || $item instanceof PageProposal || $item instanceof PublicationAgreement);
        $ecoles = $this->representation->parSite(EloquentCollection::make(array_map(fn (Model $item) => $item->getRelationValue('campus'), array_values($ecrites)))->filter()->unique('id'));
        $droits = QuiAgit::droits($gestes) + ['nommer' => in_array('acces', $gestes, true)];
        $lignes = [];
        foreach ($references as $reference) {
            $cle = $reference->source.'.'.$reference->id;
            // Décidée par un collègue entre les deux lectures : elle n'attend plus.
            if (isset($demandes[$cle])) {
                $lignes[] = $this->ligne($cle, (string) $reference->source, $demandes[$cle], Carbon::parse($reference->depuis), (string) $reference->filtre, $acteur, $droits + ($ecoles[$demandes[$cle]->getAttribute('campus_id')] ?? []));
            }
        }

        return $lignes;
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int,covariant Model>
     */
    private function lire(string $source, array $ids): Collection
    {
        $requete = match ($source) {
            'rubriques' => CampusSectionProposal::query()->with('campus.institution'),
            'formations' => ProgramProposal::query()->with(['campus.institution', 'formation']),
            'horaires' => PageProposal::query()->with('campus.institution'),
            'accords' => PublicationAgreement::query()->with('campus.institution'),
            'premiere' => CampusPublicationProposal::query()->select('campus_publication_proposals.*')
                ->selectRaw("(status in ('a_confirmer', 'confirmee') and ".CampusPublicationProposal::changee().') as depassee')->with('campus.institution'),
            'releves' => SchoolReport::query()->select(['id', 'author_id', 'origin', 'school_name', 'city', 'district', 'status', 'evidence'])->withCount('photos'),
            'representation' => RepresentationRequest::query()->with('campus.institution'),
            'gouvernance' => GovernanceCase::query()->with(['institution', 'campus']),
            'candidatures' => RelayApplication::query()->with('user:id,name'),
            'assistance', 'acces' => AccessCase::query()->with(['campus.institution', 'user:id,name']),
            'messages' => PublicRequest::query()->select(['id', 'kind', 'state', 'campus_id', 'opened_at', 'versions', 'current_revision', 'decision', 'reply_state'])->with('campus.institution'),
            default => throw new \LogicException('Source inconnue : '.$source),
        };

        return $requete->whereKey($ids)->get()->toBase();
    }

    /** @param array<string,bool> $droits */
    private function ligne(string $cle, string $source, Model $item, Carbon $depuis, string $filtre, User $acteur, array $droits): LigneATraiter
    {
        $sienne = $item->getAttribute('author_id') === $acteur->id || $item->getAttribute('user_id') === $acteur->id;
        $ligne = match (true) {
            $item instanceof CampusSectionProposal => [
                'changement' => $item->urgent ? 'À retirer de la page : '.Str::lcfirst(CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section) : ContenuRubrique::resume($item),
                'retrait' => $item->urgent, 'empechement' => QuiAgit::correction($item, $item->campus, $acteur, $droits)->attend,
                'adresse' => route('admin.rubriques.index', array_filter(['recherche' => $this->reperer($item->campus), 'urgent' => $item->urgent ? 1 : null, 'statut' => $item->status === 'echec' ? 'a_verifier' : null])).'#demande-'.$item->id,
            ],
            $item instanceof ProgramProposal => [
                // Avant toute proposition, seul ce qui manque distingue deux questions sur la même école.
                'changement' => $item->missing && in_array($item->status, ProgramProposal::EN_PREPARATION, true) ? 'Question à l’école : '.Str::lcfirst(ProgramProposal::MANQUES[$item->missing]) : ElementFormation::resume($item),
                'empechement' => QuiAgit::correction($item, $item->campus, $acteur, $droits)->attend,
                'adresse' => route('admin.formations.index', ['recherche' => $this->reperer($item->campus)]).'#demande-'.$item->id,
            ],
            $item instanceof PageProposal => [
                'changement' => 'Horaires : '.PageProposal::libelle($item->shifts), 'empechement' => QuiAgit::horaires($item, $acteur, $droits)->attend,
                'adresse' => $item->status === 'envoyee' ? route('admin.relecture') : route('admin.publication.index'),
            ],
            $item instanceof PublicationAgreement => [
                'changement' => $item->section->titre().' : '.($item->note() ? 'un accord noté par NTanova' : 'un accord de l’école'), 'empechement' => QuiAgit::accord($item, $acteur, $droits)->attend,
                'adresse' => $item->note() ? route('admin.accords.site', [$item->campus, $item->section]) : route('admin.accords'),
            ],
            $item instanceof CampusPublicationProposal => [
                'changement' => $item->campus->public_number ? 'La page entière, pour son retour en ligne' : 'La page entière, pour la première fois',
                'empechement' => ($qui = QuiAgit::premiere($item, $acteur, $droits + ['depassee' => $this->aRefaire($item), 'aDeux' => $item->campus->public_number !== null && ChangerPublication::retireeSurDemande($item->campus)]))->attend,
                'geste' => $qui->geste, 'etat' => $this->aRefaire($item) ? MotsDEtat::mot('page_changee', false) : null,
                'adresse' => $droits['relecture'] ? route('admin.catalogue.publier.voir', $item->campus) : route('admin.historique', ['site' => $item->campus_id]),
            ],
            $item instanceof SchoolReport => [
                'nom' => $item->school_name, 'icone' => 'lieu',
                // Un relevé de terrain n'a ni ville ni quartier : le repère écrit sur place dit où regarder.
                'lieu' => $this->lieu($item->district, $item->city) ?? $this->mots($item->evidence['repere'] ?? null),
                'changement' => SchoolReport::SOURCES[$item->origin].match ((int) $item->getAttribute('photos_count')) {
                    0 => '', 1 => ', avec 1 photo', default => ', avec '.$item->getAttribute('photos_count').' photos'
                },
                'etat' => $item->status === 'examen' ? SchoolReport::ETATS['examen'] : null,
                'empechement' => $sienne && $item->origin !== 'administration' ? QuiAgit::DECIDER : null,
                'adresse' => $sienne && $item->origin !== 'administration' ? null : route('admin.signalements.examiner', $item),
            ],
            $item instanceof RepresentationRequest => [
                'changement' => 'Une personne demande à être '.Str::lcfirst($item->role->libelle()), 'icone' => 'acces', 'empechement' => $sienne ? QuiAgit::DECIDER : null, 'adresse' => route('admin.representation.index'),
            ],
            $item instanceof GovernanceCase => [
                'nom' => $item->institution->name ?? 'École supprimée', 'lieu' => $item->campus?->nomEtVille(), 'changement' => 'Un désaccord sur qui dirige l’école', 'icone' => 'acces',
                'adresse' => route('admin.gouvernance.voir', $item->institution_id),
            ],
            $item instanceof RelayApplication => [
                'nom' => $item->user->name ?? 'Candidature de relais', 'changement' => 'Candidature de relais : veut visiter des écoles', 'icone' => 'compte', 'empechement' => $sienne ? QuiAgit::DECIDER : null, 'adresse' => route('admin.relais'),
            ],
            $item instanceof AccessCase => [
                // Qui gère les accès voit déjà chaque personne ; l'aide aux comptes lit seulement l'école, et l'écran dit pourquoi.
                'nom' => $droits['nommer'] ? $item->user->name : ($item->campus->institution->name ?? 'Aide à un compte'), 'lieu' => $droits['nommer'] ? $item->campus?->institution?->nomEtLieux() : null, 'changement' => '« '.AccessCase::MOTIFS[$item->topic].' »', 'icone' => 'acces',
                'empechement' => $sienne ? QuiAgit::DECIDER : null, 'adresse' => $sienne ? null : route('aide.'.$source.'.consulter', $item),
            ],
            $item instanceof PublicRequest => $this->message($item) + [
                'icone' => 'message',
                'retrait' => $item->kind === 'retrait' && $item->decision === null, 'etat' => $item->state === 'en_attente' ? Traiter::ETATS['en_attente'] : Traiter::reste($item), 'adresse' => route('admin.messages.detail', $item),
            ],
            default => throw new \LogicException('Demande inconnue.'),
        };
        $site = $item->getRelationValue('campus');
        $retrait = $ligne['retrait'] ?? false;
        $etat = (string) $item->getAttribute('status');
        $enEchec = $etat === 'echec';

        return new LigneATraiter(
            cle: $cle,
            nom: $ligne['nom'] ?? ($site instanceof Campus && $site->institution instanceof Institution ? $site->institution->name : 'École supprimée'),
            changement: Str::limit($ligne['changement'], 130),
            lieu: $ligne['lieu'] ?? ($site instanceof Campus ? $this->lieu($site->label, implode(', ', array_filter([$site->district ?? $site->neighbourhood, $site->city])) ?: null) : null),
            depuis: $depuis,
            filtre: $filtre,
            icone: match (true) {
                $retrait => 'alerte', $enEchec => 'oeil', default => $ligne['icone'] ?? 'crayon'
            },
            etat: match (true) {
                $filtre === DemandesATraiter::GARDEE => MotsDEtat::mot('desaccord', false),
                $enEchec => $item->getAttribute('operation') === 'retirer' ? 'Toujours visible' : 'Toujours pas visible',
                $retrait => MotsDEtat::mot('retrait_demande', false),
                $item instanceof CampusPublicationProposal && $this->aRefaire($item) => $ligne['etat'] ?? null,
                in_array($etat, ['acceptee', 'confirmee', 'verifie'], true) => MotsDEtat::mot('acceptee', false),
                $etat === 'precision' || $item instanceof ProgramProposal && in_array($etat, ProgramProposal::EN_PREPARATION, true) => MotsDEtat::mot($etat, false),
                default => $ligne['etat'] ?? null,
            },
            retrait: $retrait,
            // Publiée : plus personne ne décide, le contrôle recommence tout seul.
            empechement: $enEchec ? null : $ligne['empechement'] ?? null,
            adresse: $enEchec ? route('admin.historique', ['site' => $item->getAttribute('campus_id'), 'statut' => 'echec']) : $ligne['adresse'],
            siteId: $site instanceof Campus ? $site->id : null,
            institutionId: $site instanceof Campus ? $site->institution_id : null,
            numero: $site instanceof Campus ? $site->public_number : null,
            enEchec: $enEchec,
            geste: $ligne['geste'] ?? null,
        );
    }

    /**
     * Les premiers mots, pour qui peut ouvrir ce message. Le nom, la coordonnée et la précision d'un retrait restent dans la demande.
     *
     * @return array{nom: string, changement: string, lieu?: string}
     */
    private function message(PublicRequest $item): array
    {
        $contenu = $item->contenu();
        $lu = fn (string $champ): ?string => $this->mots($contenu[$champ] ?? null);
        $texte = $lu($item->kind === 'contact' ? 'message' : 'correction');
        $information = isset($contenu['information']) ? ', '.Str::lcfirst(Formulaire::lisible('information', $contenu['information'])) : '';

        return [
            'nom' => $item->campus->institution->name ?? $lu('nomEcole') ?? ($item->kind === 'contact' ? 'Message reçu' : 'École à reconnaître'),
            'changement' => match (true) {
                // Fait : dire ce qui reste, plus ce qui était demandé.
                $item->kind === 'retrait' && $item->decision !== null => (Traiter::LIBELLES[$item->decision] ?? 'Décision prise').'. Il reste à '.($item->reply_state === 'a_faire' ? 'répondre à la personne.' : 'classer le message.'),
                $item->kind === 'retrait' && isset($contenu['aRetirer']) => 'À retirer de la page : '.MotsDesMessages::RETRAITS[$contenu['aRetirer']],
                $texte === null => MotsDesMessages::NATURES[$item->kind],
                $item->kind === 'erreur' => "Erreur signalée{$information} : « {$texte} »",
                default => "« {$texte} »",
            },
        ] + (($lieu = $this->lieu($lu('repere'), $lu('ville'))) === null ? [] : ['lieu' => $lieu]);
    }

    private function mots(mixed $texte): ?string
    {
        return is_string($texte) && filled($texte) ? Str::limit(Str::squish($texte), self::MOTS, '…', preserveWords: true) : null;
    }

    private function lieu(?string ...$morceaux): ?string
    {
        return implode(' · ', array_filter($morceaux)) ?: null;
    }

    private function reperer(Campus $site): string
    {
        return (string) ($site->public_number ?? $site->institution->name);
    }

    /** Lue par l'école, puis changée ; ou confirmée par une personne dont l'accès ne vaut plus. L'écran de la page dit la même chose. */
    private function aRefaire(CampusPublicationProposal $page): bool
    {
        if (! $page->getAttribute('depassee') && $page->status === 'confirmee') {
            $page->setAttribute('depassee', ! $this->confirmation->ouiValable($page, $page->campus));
        }

        return (bool) $page->getAttribute('depassee');
    }
}
