<x-mise-en-page :titre="$ecole->name">
    <p><a href="{{ route('mon-compte') }}">Changer d’établissement</a></p>
    <h2>Choisir une fonction</h2>
    <p>Chaque fonction vous donne accès aux tâches qui lui sont confiées.</p>
    @foreach ($contextes as $contexte)
        <a class="choix" href="{{ $contexte['url'] }}"><strong>{{ $contexte['nom'] }}</strong><span>{{ $contexte['detail'] }}</span></a>
    @endforeach
    @foreach ($titres as $titre)
        <a class="choix" href="{{ route('promoteur.voir',$titre) }}">
            <strong>Promoteur</strong><span>{{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}</span>
        </a>
    @endforeach
    @foreach ($mandats as $mandat)
        <a class="choix" href="{{ route('ecole.espace', $mandat) }}">
            <strong>{{ $mandat->libelle() }}</strong>
            <span>{{ $mandat->campus?->displayName() ?? 'Tout l’établissement' }}</span>
        </a>
    @endforeach
</x-mise-en-page>
