<?php

namespace App\Actions\Pilotage;

use App\Actions\Formations\ElementFormation;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\Demandes\Demande;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Ce qui attend l'école, et ce qu'elle vient de refuser ou de laisser sans réponse : rien à faire ici pour NTanova, mais à savoir. */
final class ReponsesDesEcoles
{
    private const MONTREES = 3;

    /** @return array{attente: list<array{libelle: string, nombre: int, adresse: string}>, reponses: list<array{nom: string, changement: string, etat: string, quand: string, raison: ?string, adresse: string}>} */
    public function lire(): array
    {
        $actifs = fn ($site) => $site->active();
        $enCours = fn (string $modele, string $etat): int => $modele::query()->where('status', $etat)->whereHas('campus', $actifs)->count();
        $aConfirmer = $enCours(CampusSectionProposal::class, 'a_confirmer') + $enCours(ProgramProposal::class, 'a_confirmer')
            + PublicationAgreement::query()->aConfirmer()->whereHas('campus', $actifs)->count();
        $precisions = $enCours(CampusSectionProposal::class, 'precision') + $enCours(ProgramProposal::class, 'precision') + $enCours(PageProposal::class, 'precision');
        $attente = [
            ['libelle' => 'À confirmer par l’école', 'nombre' => $aConfirmer, 'adresse' => route('admin.historique', ['statut' => 'a_confirmer', 'origine' => 'ntanova'])],
            ['libelle' => 'Précision demandée', 'nombre' => $precisions, 'adresse' => route('admin.historique', ['statut' => 'precision'])],
        ];
        $recentes = fn (string $modele, string|array $avec) => $modele::query()->chezEcole()->where('status', '!=', 'a_confirmer')->whereHas('campus', $actifs)
            ->with($avec)->orderByDesc('updated_at')->limit(self::MONTREES)->get();
        $reponses = $recentes(CampusSectionProposal::class, 'campus.institution')->toBase()
            ->merge($recentes(ProgramProposal::class, ['campus.institution', 'formation'])->toBase())->sortByDesc('updated_at')->take(self::MONTREES)
            ->map(fn (CampusSectionProposal|ProgramProposal $item): array => [
                'nom' => $item->campus->institution->name,
                'changement' => Str::limit($item instanceof ProgramProposal ? ElementFormation::resume($item) : ContenuRubrique::resume($item), 90),
                'etat' => $item->etat(),
                'quand' => Demande::depuis('Reçue', $item->updated_at, true),
                'raison' => $item->status === 'refusee' ? (Arr::last($item->dialogue ?? [], fn (array $e): bool => $e['geste'] === 'refuser')['texte'] ?? null) : null,
                'adresse' => route('admin.historique', ['site' => $item->campus_id, 'statut' => $item->status]),
            ])->values()->all();

        return ['attente' => array_values(array_filter($attente, fn (array $etat): bool => $etat['nombre'] > 0)), 'reponses' => $reponses];
    }
}
