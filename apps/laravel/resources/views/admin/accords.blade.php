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
        <article class="dossier">
            <h2>{{ $item->campus->institution->name }} · {{ $item->campus->displayName() }}</h2>
            <p>École nº {{ $item->campus->public_number ?? 'non attribué' }}</p>
            <x-version-accord :item="$item"/>
            @if ($comparaison = App\Support\Demandes\SuiviAccord::comparaison($item, $item->campus))<x-comparaison :comparaison="$comparaison"/>@endif
            @if ($item->note())
                <p><a href="{{ route('admin.accords.site', [$item->campus, $item->section]) }}">Ouvrir cet accord</a></p>
            @else
            <form method="post" action="{{ route('admin.accords.traiter',$item) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                @if ($item->status === 'soumis')
                    <p>Vérifie la portée de l’accord et chaque valeur auprès du bon établissement.</p>
                    <button name="geste" value="verifier">Accepter</button>
                @elseif ($item->status === 'verifie')
                    <button name="geste" value="publier">Publier</button>
                @endif
                <details>
                    <summary>{{ $item->status === 'soumis' ? 'Refuser' : 'Retirer' }}</summary>
                    <label>Motif destiné à l’école <textarea name="motif" maxlength="300"></textarea></label>
                    <button name="geste" value="{{ $item->status === 'soumis' ? 'refuser' : 'retirer' }}" class="secondaire">{{ $item->status === 'soumis' ? 'Refuser' : 'Retirer cet accord' }}</button>
                </details>
            </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune rubrique à contrôler.</x-ui.vide>
    @endforelse
    {{ $accords->links() }}
</x-mise-en-page>
