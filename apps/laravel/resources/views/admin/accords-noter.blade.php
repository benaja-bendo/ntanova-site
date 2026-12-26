<x-ui.bloc aria-labelledby="titre-noter">
    <h2 id="titre-noter">Noter un accord reçu</h2>
    <p>Une école sans compte t’a dit oui, au téléphone ou sur place, pour ses prix ou son numéro.</p>
    <form method="get" action="{{ route('admin.accords') }}" role="search">
        <label for="ecole">Nom ou numéro de l’école</label>
        <input id="ecole" type="search" name="ecole" maxlength="120" value="{{ $ecole }}" required>
        <button>Chercher</button>
    </form>
    @if ($trouvees)
        @forelse ($trouvees as ['site' => $site, 'obstacle' => $obstacle])
            <article>
                <h3>{{ $site->institution->name }} · {{ $site->nomEtVille() }}</h3>
                <p class="indication">nº {{ $site->public_number }}</p>
                @if ($obstacle)
                    <p><x-raison :phrase="$obstacle" :ecole="$site->institution_id"/></p>
                @else
                    <p>
                        <a href="{{ route('admin.accords.site', [$site, 'frais']) }}">Ses prix</a>
                        · <a href="{{ route('admin.accords.site', [$site, 'telephone']) }}">Son numéro</a>
                    </p>
                @endif
            </article>
        @empty
            <x-ui.vide>Aucune page publiée ne correspond. Vérifie le nom, ou publie d’abord la page de cette école.</x-ui.vide>
        @endforelse
    @endif
</x-ui.bloc>
