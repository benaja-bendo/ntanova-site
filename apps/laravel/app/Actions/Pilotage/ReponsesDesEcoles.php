<?php

namespace App\Actions\Pilotage;

use App\Actions\Formations\ElementFormation;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\Demandes\Demande;
use App\Support\Demandes\MotsDEtat;
use App\Support\Demandes\SuiviRubrique;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Ce qui attend l'école, et ce qu'elle vient de refuser ou de laisser sans réponse : rien à faire ici pour NTanova, mais à savoir. */
final class ReponsesDesEcoles
{
    private const MONTREES = 3;

    /**
     * @param  bool  $dossier  Cette personne peut ouvrir le dossier d'une école.
     * @return array{attente: list<array{libelle: string, nombre: int, adresse: string}>, reponses: list<array{nom: string, changement: string, effet: string, etat: string, quand: string, raison: ?string, adresse: string}>}
     */
    public function lire(bool $dossier = true): array
    {
        $attente = [];
        foreach ($this->chezElles() as $statut => [$origine, $demandes]) {
            $nombre = array_sum(array_map(fn (Builder $q): int => $q->count(), $demandes));
            if ($nombre > 0) {
                $attente[] = ['libelle' => MotsDEtat::mot($statut, false), 'nombre' => $nombre, 'adresse' => route('admin.historique', ['statut' => $statut, 'origine' => $origine])];
            }
        }

        return ['attente' => $attente, 'reponses' => $this->reponses(null, $dossier)];
    }

    /**
     * Les mêmes demandes pour une seule école, une par une : ce qu'elle doit faire, et ce que NTanova attend d'elle.
     *
     * @param  bool  $publier  Cette personne peut ouvrir l'écran d'un accord.
     * @return array{attente: list<array{titre: string, etat: string, phrase: string, quand: string, question: ?string, adresse: ?string}>, reponses: list<array{nom: string, changement: string, effet: string, etat: string, quand: string, raison: ?string, retire: ?string, suite: ?string, adresse: string}>}
     */
    public function pourSite(Campus $site, bool $publier): array
    {
        $attente = [];
        foreach ($this->chezElles($site) as [, $demandes]) {
            foreach ($demandes as $requete) {
                foreach ($requete->oldest()->get() as $item) {
                    if (! $item instanceof PublicationAgreement || $item->attendEcole()) {
                        $attente[] = $this->chezElle($item, $site, $publier);
                    }
                }
            }
        }

        return ['attente' => $attente, 'reponses' => $this->reponses($site)];
    }

    /**
     * Ce que seule l'école peut faire avancer, par état : une seule liste de conditions pour l'accueil et pour un dossier.
     *
     * @return array<string, array{string, list<Builder<covariant Model>>}>
     */
    private function chezElles(?Campus $site = null): array
    {
        $la = fn (Builder $q): Builder => $q->whereIn('campus_id', Campus::query()->active()->when($site, fn ($lieu) => $lieu->whereKey($site?->id))->select('id'));

        return [
            'a_confirmer' => ['ntanova', [$la(CampusSectionProposal::query()->where('status', 'a_confirmer')), $la(ProgramProposal::query()->with('formation')->where('status', 'a_confirmer')), $la(PublicationAgreement::query()->aConfirmer()),
                // Une page changée depuis l'envoi est revenue chez NTanova : elle est dans la liste.
                $la(CampusPublicationProposal::query()->where('status', 'a_confirmer')->whereRaw('not '.CampusPublicationProposal::changee()))]],
            // Une précision que NTanova se demande à elle-même est dans la liste, pas ici.
            'precision' => ['ecole', [$la(CampusSectionProposal::query()->pourEcole()->where('status', 'precision')), $la(ProgramProposal::query()->with('formation')->pourEcole()->where('status', 'precision')), $la(PageProposal::query()->where('status', 'precision'))]],
            'contactee' => ['ntanova', [$la(ProgramProposal::query()->with('formation')->where('status', 'contactee'))]],
        ];
    }

    /** @return array{titre: string, etat: string, phrase: string, quand: string, question: ?string, adresse: ?string} */
    private function chezElle(Model $item, Campus $site, bool $publier): array
    {
        $question = $item instanceof PublicationAgreement ? null : Arr::last($item->getAttribute('dialogue') ?? [], fn (array $e): bool => $e['geste'] === 'preciser')['texte'] ?? null;

        return match (true) {
            $item instanceof PublicationAgreement => [
                'titre' => $item->section->titre(), 'etat' => $item->etat(), 'question' => null,
                'phrase' => $item->status === 'verifie' ? 'L’école doit le confirmer, ou le fondateur le publier.' : 'Déjà publié. L’école peut encore le confirmer.',
                'quand' => Demande::depuis('Noté', $item->agreed_at, true),
                'adresse' => $publier ? route('admin.accords.site', [$site, $item->section]) : null,
            ],
            $item instanceof CampusPublicationProposal => [
                'titre' => 'La page entière, avant sa mise en ligne', 'etat' => $item->etat(), 'question' => null,
                'phrase' => 'L’école lit sa page. Elle peut répondre jusqu’au '.Enseignement::date($item->confirmation_due_at).'. Rien n’est en ligne avant.',
                'quand' => Demande::depuis('Envoyée', $item->updated_at, true), 'adresse' => route('admin.catalogue.publier.voir', $site),
            ],
            $item instanceof PageProposal => [
                'titre' => 'Horaires : '.PageProposal::libelle($item->shifts), 'etat' => $item->etat(), 'question' => $question,
                'phrase' => 'L’école doit répondre à ta question.', 'quand' => Demande::depuis('Reçue', $item->created_at, true), 'adresse' => route('admin.relecture'),
            ],
            $item instanceof CampusSectionProposal, $item instanceof ProgramProposal => [
                'titre' => Str::limit($item instanceof ProgramProposal
                    ? ($item->status === 'contactee' && $item->missing ? 'Question à l’école : '.Str::lcfirst(ProgramProposal::MANQUES[$item->missing]) : ElementFormation::resume($item))
                    : ContenuRubrique::resume($item), 130),
                'etat' => $item->etat(), 'question' => $item->status === 'precision' ? $question : null,
                'phrase' => match ($item->status) {
                    'a_confirmer' => 'L’école peut répondre jusqu’au '.Enseignement::date($item->confirmation_due_at).'. Rien ne paraît avant sa réponse.',
                    'contactee' => 'L’école a été jointe. Quand elle répond, la personne qui a posé la question note sa réponse.',
                    default => 'L’école doit répondre à ta question.',
                },
                'quand' => Demande::depuis(SuiviRubrique::verbe($item, false), $item->created_at, true),
                'adresse' => ($item instanceof ProgramProposal ? route('admin.formations.site', $site) : route('admin.rubriques.site', [$site, $item->section])).'#demande-'.$item->id,
            ],
            default => throw new \LogicException('Demande inconnue.'),
        };
    }

    /** @return list<array{nom: string, changement: string, effet: string, etat: string, quand: string, raison: ?string, retire: ?string, suite: ?string, adresse: string}> */
    private function reponses(?Campus $site = null, bool $dossier = true): array
    {
        $recentes = fn (string $modele, string|array $avec) => $modele::query()->chezEcole()->where('status', '!=', 'a_confirmer')->whereHas('campus', fn ($lieu) => $lieu->active())
            ->when($modele === CampusPublicationProposal::class, fn ($q) => $q->derniereVersion())
            ->when($site, fn ($q) => $q->where('campus_id', $site?->id))->with($avec)->orderByDesc('updated_at')->limit(self::MONTREES)->get();

        return $recentes(CampusSectionProposal::class, 'campus.institution')->toBase()
            ->merge($recentes(ProgramProposal::class, ['campus.institution', 'formation'])->toBase())
            ->merge($recentes(CampusPublicationProposal::class, 'campus.institution')->toBase())->sortByDesc('updated_at')->take(self::MONTREES)
            ->map(fn (CampusSectionProposal|ProgramProposal|CampusPublicationProposal $item): array => [
                'nom' => $item->campus->institution->name,
                'changement' => Str::limit(match (true) {
                    $item instanceof ProgramProposal => ElementFormation::resume($item),
                    $item instanceof CampusPublicationProposal => 'La page entière, avant sa mise en ligne',
                    default => ContenuRubrique::resume($item),
                }, 90),
                'effet' => $item instanceof CampusPublicationProposal ? 'Rien n’est paru' : 'La page n’a pas changé',
                'etat' => $item->etat(),
                'quand' => Demande::depuis('Reçue', $item->updated_at, true),
                'raison' => $item->raisonDuRefus(),
                'retire' => $item->accordRetire(),
                // Une page à reprendre : l'écran de préparation est la suite, tant qu'elle est en brouillon.
                'suite' => $item instanceof CampusPublicationProposal && $item->campus->publication === Publication::Brouillon ? route('admin.catalogue.publier.voir', $item->campus_id) : null,
                // La page se prépare de nouveau depuis le dossier, pas depuis l'historique.
                'adresse' => $dossier && $item instanceof CampusPublicationProposal ? route('admin.catalogue.site', $item->campus_id).'#titre-chez-ecole'
                    : route('admin.historique', ['site' => $item->campus_id, 'statut' => $item->status]),
            ])->values()->all();
    }
}
