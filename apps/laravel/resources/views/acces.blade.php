<x-mise-en-page titre="Mes accès et mes départs">
    <p>Rendre un accès ne ferme pas votre compte. Il faudra une nouvelle invitation pour le reprendre.</p>
    @forelse ($ecoles as $ecole)
        <h2>{{ $ecole->name }}</h2>
        @foreach ($ecole->memberships as $m)
            <article class="dossier">
                <h3>{{ $m->libelle() }} · {{ $m->campus?->nomEtVille($ecole->memberships->pluck('campus')) ?? 'Tout l’établissement' }}</h3>
                <p>{{ $m->etatLisible() }}</p>
                <x-dates-mandat :debut="$m->starts_at" :fin="$m->ends_at"/>
                @if (!$m->revoked_at)
                    <p><a class="lien-compte" href="{{ route('acces.consequences',[$ecole,'mandat'=>$m->id]) }}">Rendre seulement cet accès</a></p>
                @endif
            </article>
        @endforeach
        @if ($ecole->titres->isNotEmpty())<p>Fonction de promoteur déclarée</p>@endif
        @foreach ($contextes->get($ecole->id,[]) as $contexte)
            <p><a class="lien-compte" href="{{ $contexte['url'] }}">{{ $contexte['nom'] }} · {{ $contexte['detail'] }}</a></p>
        @endforeach
        @if ($contextes->has($ecole->id) || $ecole->titres->isNotEmpty() || $ecole->memberships->whereNull('revoked_at')->isNotEmpty())
            <p><a class="lien-compte" href="{{ route('acces.consequences',$ecole) }}">Examiner les conséquences d’un départ de cette école</a></p>
        @endif
    @empty
        <x-ui.vide>{{ $enPause ? 'Vos accès scolaires sont liés à des essais aujourd’hui en pause. Ils ne sont pas détaillés ici.' : 'Vous n’avez encore aucun accès scolaire.' }}</x-ui.vide>
    @endforelse
    {{ $ecoles->links() }}
</x-mise-en-page>
