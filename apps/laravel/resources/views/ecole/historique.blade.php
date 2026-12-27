@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Historique de l’accès" :retour="['adresse' => AdressesEcole::equipe($direction), 'libelle' => 'Mon équipe']">
    <h2>{{ $personne->user->name }}</h2>
    <p>{{ \App\Support\AccesEnPhrases::membre($personne) }}</p>
    <p class="indication">{{ $personne->campus?->displayName() ?? 'Tous les lieux de l’école' }}</p>
    @forelse ($journal as $entree)
        <article class="dossier">
            <h3>{{ ['accorde'=>'Accès donné','suspendu'=>'Accès mis en pause','retabli'=>'Accès rouvert','retire'=>'Accès retiré','motif_retablissement'=>'Pourquoi l’accès a été rouvert'][$entree->event] ?? 'Changement' }}</h3>
            <p>{{ $entree->created_at->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}</p>
            @if ($entree->properties['motif'] ?? null)<p>{{ $entree->properties['motif'] }}</p>@endif
        </article>
    @empty
        <x-ui.vide>Aucun changement enregistré ici.</x-ui.vide>
    @endforelse
    {{ $journal->links() }}
</x-mise-en-page>
