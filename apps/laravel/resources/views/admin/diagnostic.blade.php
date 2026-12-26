@use('App\Support\Demandes\Place')
<x-mise-en-page titre="Demande d’aide">
    <p><a href="{{ route('aide.'.$file.'.index') }}">Toutes les demandes d’aide</a></p>
    <h2>{{ \App\Models\AccessCase::MOTIFS[$cas->topic] }}</h2>
    @if ($personne)
        <p><strong>{{ $personne->name }}</strong> · <a href="{{ route('admin.utilisateurs.voir', $personne) }}">Voir la personne et tous ses accès</a></p>
    @else
        <p class="indication">{{ \App\Models\AccessCase::NOM_CACHE }}</p>
    @endif
    @if ($cas->campus)<p>{{ $cas->campus->institution?->name ?? 'École indisponible' }} · {{ $cas->campus->displayName() }}</p>@endif
    <h3>Ce que l’on sait</h3>
    <ul>@foreach ($messages as $info)<li>{{ $info }}</li>@endforeach</ul>
    <p class="indication">Ta visite ici est notée. Tu ne vois rien des élèves, des notes ni des documents de l’école.</p>
    <form method="post" action="{{ Place::garder(route('aide.'.$file.'.traiter', $cas)) }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $cas->revision }}">
        <x-reponse-aide :cas="$cas"/>
        @if ($file==='assistance')
            <h2>Ce n’est pas à toi de répondre ?</h2>
            <button class="secondaire" name="geste" value="acces" formnovalidate>Confier à la gestion des accès</button>
            @if ($cas->directionDisponible())
                <button class="secondaire" name="geste" value="direction" formnovalidate>Confier à la direction de l’école</button>
            @endif
        @endif
    </form>
</x-mise-en-page>
