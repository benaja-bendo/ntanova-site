<x-mise-en-page :titre="$ecole->name">
    <p><a href="{{ route('mon-compte') }}">Changer d’établissement</a></p>
    <h2>Choisir une fonction</h2>
    <p>Chaque fonction vous donne accès aux tâches qui lui sont confiées.</p>
    @foreach ($mandats as $mandat)
        <a class="choix" href="{{ route('ecole.espace', $mandat) }}">
            <strong>{{ $mandat->role->libelle() }}</strong>
            <span>{{ $mandat->campus?->displayName() ?? 'Tout l’établissement' }}</span>
        </a>
    @endforeach
</x-mise-en-page>
