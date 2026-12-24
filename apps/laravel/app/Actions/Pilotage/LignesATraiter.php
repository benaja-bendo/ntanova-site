<?php

namespace App\Actions\Pilotage;

use App\Actions\Formations\ElementFormation;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Met en mots les demandes d'une page de la liste : une lecture par source présente, jamais une par ligne.
 * Aucun contact, aucun texte de message, aucune comparaison : ils s'ouvrent avec la demande.
 */
final class LignesATraiter
{
    private const DECIDER = 'Une autre personne doit décider.';

    private const PUBLIER = 'Une autre personne doit publier.';

    private const MESSAGES = ['contact' => 'Un message pour NTanova', 'absente' => 'Une école absente de l’annuaire', 'erreur' => 'Une erreur sur une page', 'retrait' => 'Une information à retirer de la page'];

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
        $lignes = [];
        foreach ($references as $reference) {
            $cle = $reference->source.'.'.$reference->id;
            // Décidée par un collègue entre les deux lectures : elle n'attend plus.
            if (isset($demandes[$cle])) {
                $lignes[] = $this->ligne($cle, (string) $reference->source, $demandes[$cle], Carbon::parse($reference->depuis), (string) $reference->filtre, $acteur, $gestes);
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
            'premiere' => CampusPublicationProposal::query()->with('campus.institution'),
            'releves' => SchoolReport::query()->select(['id', 'author_id', 'origin', 'school_name', 'city', 'district', 'status'])->withCount('photos'),
            'representation' => RepresentationRequest::query()->with('campus.institution'),
            'gouvernance' => GovernanceCase::query()->with(['institution', 'campus']),
            'candidatures' => RelayApplication::query(),
            'assistance', 'acces' => AccessCase::query()->with('campus.institution'),
            'messages' => PublicRequest::query()->select(['id', 'kind', 'state', 'campus_id'])->with('campus.institution'),
            default => throw new \LogicException('Source inconnue : '.$source),
        };

        return $requete->whereKey($ids)->get()->toBase();
    }

    /** @param list<string> $gestes */
    private function ligne(string $cle, string $source, Model $item, Carbon $depuis, string $filtre, User $acteur, array $gestes): LigneATraiter
    {
        $sienne = $item->getAttribute('author_id') === $acteur->id || $item->getAttribute('user_id') === $acteur->id;
        $ligne = match (true) {
            $item instanceof CampusSectionProposal => [
                'changement' => $item->urgent ? 'À retirer de la page : '.Str::lcfirst(CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section) : ContenuRubrique::resume($item),
                'retrait' => $item->urgent, 'empechement' => $this->correction($item, $acteur, $gestes),
                'adresse' => route('admin.rubriques.index', array_filter(['recherche' => $this->reperer($item->campus), 'urgent' => $item->urgent ? 1 : null, 'statut' => $item->status === 'echec' ? 'a_verifier' : null])).'#demande-'.$item->id,
            ],
            $item instanceof ProgramProposal => [
                'changement' => ElementFormation::resume($item), 'empechement' => $this->correction($item, $acteur, $gestes),
                'adresse' => route('admin.formations.index', ['recherche' => $this->reperer($item->campus)]).'#demande-'.$item->id,
            ],
            $item instanceof PageProposal => [
                'changement' => 'Horaires : '.PageProposal::libelle($item->shifts), 'empechement' => ! $sienne ? null : ($item->status === 'acceptee' ? self::PUBLIER : self::DECIDER),
                'adresse' => $item->status === 'envoyee' ? route('admin.relecture') : route('admin.publication.index'),
            ],
            $item instanceof PublicationAgreement => [
                'changement' => $item->section->titre().' : '.($item->note() ? 'un accord noté par NTanova' : 'un accord de l’école'), 'empechement' => $this->accord($item, $acteur, $gestes),
                'adresse' => $item->note() ? route('admin.accords.site', [$item->campus, $item->section]) : route('admin.accords'),
            ],
            $item instanceof CampusPublicationProposal => [
                'changement' => 'La page entière, pour la première fois', 'empechement' => $sienne && ! in_array('publier_sans_compte', $gestes, true) ? self::DECIDER : null,
                'adresse' => in_array('relire', $gestes, true) ? route('admin.catalogue.publier.voir', $item->campus) : route('admin.historique', ['site' => $item->campus_id]),
            ],
            $item instanceof SchoolReport => [
                'nom' => $item->school_name, 'lieu' => $this->lieu($item->district, $item->city), 'icone' => 'lieu',
                'changement' => SchoolReport::SOURCES[$item->origin].match ((int) $item->getAttribute('photos_count')) {
                    0 => '', 1 => ', avec 1 photo', default => ', avec '.$item->getAttribute('photos_count').' photos'
                },
                'etat' => $item->status === 'examen' ? SchoolReport::ETATS['examen'] : null,
                'empechement' => $sienne && $item->origin !== 'administration' ? self::DECIDER : null,
                'adresse' => $sienne && $item->origin !== 'administration' ? null : route('admin.signalements.examiner', $item),
            ],
            $item instanceof RepresentationRequest => [
                'changement' => 'Une personne demande à être '.Str::lcfirst($item->role->libelle()), 'icone' => 'acces', 'empechement' => $sienne ? self::DECIDER : null, 'adresse' => route('admin.representation.index'),
            ],
            $item instanceof GovernanceCase => [
                'nom' => $item->institution->name ?? 'École supprimée', 'lieu' => $item->campus?->nomEtVille(), 'changement' => 'Un désaccord sur qui dirige l’école', 'icone' => 'acces',
                'adresse' => route('admin.gouvernance.voir', $item->institution_id),
            ],
            $item instanceof RelayApplication => [
                'nom' => 'Candidature de relais', 'changement' => 'Une personne veut visiter des écoles', 'icone' => 'compte', 'empechement' => $sienne ? self::DECIDER : null, 'adresse' => route('admin.relais'),
            ],
            $item instanceof AccessCase => [
                'nom' => $item->campus->institution->name ?? 'Aide à un compte', 'changement' => '« '.AccessCase::MOTIFS[$item->topic].' »', 'icone' => 'acces',
                'empechement' => $sienne ? self::DECIDER : null, 'adresse' => $sienne ? null : route('aide.'.$source.'.consulter', $item),
            ],
            $item instanceof PublicRequest => [
                'nom' => $item->campus->institution->name ?? ($item->kind === 'contact' ? 'Message reçu' : 'École à reconnaître'), 'changement' => self::MESSAGES[$item->kind], 'icone' => 'message',
                'retrait' => $item->kind === 'retrait', 'etat' => $item->state === 'en_attente' ? 'En attente' : null, 'adresse' => route('admin.messages.detail', $item),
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
            changement: Str::limit($ligne['changement'], 90),
            lieu: $ligne['lieu'] ?? ($site instanceof Campus ? $this->lieu($site->label, implode(', ', array_filter([$site->district ?? $site->neighbourhood, $site->city])) ?: null) : null),
            depuis: $depuis,
            filtre: $filtre,
            icone: match (true) {
                $retrait => 'alerte', $enEchec => 'oeil', default => $ligne['icone'] ?? 'crayon'
            },
            etat: match (true) {
                $enEchec => $item->getAttribute('operation') === 'retirer' ? 'Toujours visible' : 'Toujours pas visible',
                $retrait => MotsDEtat::mot('retrait_demande', false),
                in_array($etat, ['acceptee', 'confirmee', 'verifie'], true) => MotsDEtat::mot('acceptee', false),
                default => $ligne['etat'] ?? null,
            },
            retrait: $retrait,
            empechement: $ligne['empechement'] ?? null,
            adresse: $enEchec ? route('admin.historique', ['site' => $item->getAttribute('campus_id'), 'statut' => 'echec']) : $ligne['adresse'],
            siteId: $site instanceof Campus ? $site->id : null,
            numero: $site instanceof Campus ? $site->public_number : null,
            enEchec: $enEchec,
        );
    }

    private function lieu(?string ...$morceaux): ?string
    {
        return implode(' · ', array_filter($morceaux)) ?: null;
    }

    private function reperer(Campus $site): string
    {
        return (string) ($site->public_number ?? $site->institution->name);
    }

    /**
     * La même règle que `publiablePar()` et que la relecture, sans une requête par ligne.
     *
     * @param  list<string>  $gestes
     */
    private function correction(CampusSectionProposal|ProgramProposal $item, User $acteur, array $gestes): ?string
    {
        if (! $item->participe($acteur) || in_array('publier_sans_compte', $gestes, true) && $item->confirmed_by !== $acteur->id) {
            return null;
        }

        return match ($item->status) {
            'envoyee' => self::DECIDER, 'acceptee', 'confirmee' => self::PUBLIER, default => null
        };
    }

    /** @param list<string> $gestes */
    private function accord(PublicationAgreement $item, User $acteur, array $gestes): ?string
    {
        $sien = $item->author_id === $acteur->id;
        if ($item->note()) {
            return match (true) {
                $item->status !== 'verifie' || in_array('publier_sans_compte', $gestes, true) => null,
                $item->confirmed_at === null => 'Le fondateur doit le publier.',
                default => $sien ? self::PUBLIER : null,
            };
        }

        return $sien ? ($item->status === 'soumis' ? self::DECIDER : self::PUBLIER) : null;
    }
}
