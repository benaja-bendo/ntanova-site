@use('App\Support\Demandes\Place')
<x-mise-en-page titre="Diagnostic de l’accès">
    <p><a href="{{ route('aide.'.$file.'.index') }}">Toutes les demandes en attente</a></p>
    <h2>{{ \App\Models\AccessCase::MOTIFS[$cas->topic] }}</h2>
    @if ($cas->campus)<p>{{ $cas->campus->institution?->name ?? 'École indisponible' }} · {{ $cas->campus->displayName() }}</p>@endif
    @foreach ($messages as $info)<p>{{ $info }}</p>@endforeach
    <p>Cette consultation est journalisée. Les contenus scolaires restent fermés.</p>
    <form method="post" action="{{ Place::garder(route('aide.'.$file.'.traiter', $cas)) }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $cas->revision }}">
        <x-reponse-aide :cas="$cas"/>
        @if ($file==='assistance')
            <h2>Transmettre la demande</h2>
            <button class="secondaire" name="geste" value="acces">Transmettre aux responsables des accès</button>
            @if ($cas->directionDisponible())
                <button class="secondaire" name="geste" value="direction">Transmettre à la direction de ce site</button>
            @endif
        @endif
    </form>
</x-mise-en-page>
