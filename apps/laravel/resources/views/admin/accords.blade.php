@use('App\Support\Demandes\SuiviAccord')
<x-mise-en-page titre="Accords de publication">
    <p><x-ui.vers-a-traiter/></p>
    @if ($aRenouveler->isNotEmpty())
        <x-ui.bloc titre="À renouveler ({{ $aRenouveler->count() }})">
            <ul>
                @foreach ($aRenouveler as $accord)
                    <li>
                        <strong>{{ $accord->campus->institution->name }}</strong> · {{ $accord->campus->nomEtVille() }}<br>
                        {{ $accord->section->titre() }} : {{ $accord->expire() ? 'fini le '.App\Support\Enseignement::date($accord->payload['fin']).', la page ne le montre plus' : 'finit le '.App\Support\Enseignement::date($accord->payload['fin']) }}
                    </li>
                @endforeach
            </ul>
        </x-ui.bloc>
    @endif
    @if ($peutNoter)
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
                            <p>{{ $obstacle }}</p>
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
        <h2>Accords en cours et en ligne</h2>
    @endif
    @forelse ($accords as $item)
        @include('admin.a-traiter.accord', ['suivi' => SuiviAccord::pour($item, $item->campus, auth()->user(), $droits)])
    @empty
        <x-ui.vide>Aucune rubrique à contrôler.</x-ui.vide>
    @endforelse
    {{ $accords->links() }}
</x-mise-en-page>
