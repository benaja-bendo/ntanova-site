<x-mise-en-page titre="Mes accès et mes départs">
    <p>Rendre une fonction ne ferme pas votre compte. Une nouvelle autorisation sera nécessaire pour la reprendre.</p>
    @forelse ($ecoles as $ecole)
        <h2>{{ $ecole->name }}</h2>
        @foreach ($ecole->memberships as $m)
            <article class="dossier">
                <h3>{{ $m->libelle() }} · {{ $m->campus?->displayName() ?? 'Tout l’établissement' }}</h3>
                <p>{{ $m->etatLisible() }}</p>
                <x-dates-mandat :debut="$m->starts_at" :fin="$m->ends_at"/>
                @if (!$m->revoked_at)
                    <p><a href="{{ route('acces.consequences',[$ecole,'mandat'=>$m->id]) }}">Rendre uniquement cette fonction</a></p>
                @endif
            </article>
        @endforeach
        @if ($ecole->titres->isNotEmpty())<p>Fonction de promoteur déclarée</p>@endif
        @if ($ecole->titres->isNotEmpty() || $ecole->memberships->whereNull('revoked_at')->isNotEmpty())
            <p><a href="{{ route('acces.consequences',$ecole) }}">Examiner les conséquences d’un départ de cette école</a></p>
        @endif
    @empty
        <p>Vous n’avez encore aucun accès scolaire.</p>
    @endforelse
    {{ $ecoles->links() }}
</x-mise-en-page>
