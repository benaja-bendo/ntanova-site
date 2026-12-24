@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Historique de l’accès">
    <a href="{{ AdressesEcole::equipe($direction) }}">Mon équipe</a>
    <h2>{{ $personne->user->name }}</h2>
    <p>{{ $personne->libelle() }} · {{ $personne->campus?->displayName() ?? 'Tout l’établissement' }}</p>
    @forelse ($journal as $entree)
        <article class="dossier">
            <h3>{{ ['accorde'=>'Attribution','suspendu'=>'Suspension','retabli'=>'Rétablissement','retire'=>'Retrait','motif_retablissement'=>'Motif du rétablissement'][$entree->event] ?? 'Changement' }}</h3>
            <p>{{ $entree->created_at->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}</p>
            @if ($entree->properties['motif'] ?? null)<p>{{ $entree->properties['motif'] }}</p>@endif
        </article>
    @empty
        <x-ui.vide>Aucun changement enregistré ici.</x-ui.vide>
    @endforelse
    {{ $journal->links() }}
</x-mise-en-page>
