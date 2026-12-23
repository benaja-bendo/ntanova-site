<x-mise-en-page titre="Accords de publication">
    <p><a href="{{ route('admin') }}">Administration</a></p>
    @if ($peutNoter)
        <section class="dossier" aria-labelledby="titre-noter">
            <h2 id="titre-noter">Noter un accord reçu</h2>
            <p>Une école sans compte vous a dit oui, au téléphone ou sur place, pour ses prix ou son numéro.</p>
            <form method="get" action="{{ route('admin.accords') }}" role="search">
                <label for="ecole">Nom ou numéro de l’école</label>
                <input id="ecole" type="search" name="ecole" maxlength="120" value="{{ $ecole }}" required>
                <button>Chercher</button>
            </form>
            @if ($trouvees)
                @forelse ($trouvees as ['site' => $site, 'obstacle' => $obstacle])
                    <article>
                        <h3>{{ $site->institution->name }} · {{ $site->displayName() }}</h3>
                        <p class="indication">nº {{ $site->public_number }}@if ($site->city) · {{ $site->city }}@endif</p>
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
                    <p>Aucune page publiée ne correspond. Vérifiez le nom, ou publiez d’abord la page de cette école.</p>
                @endforelse
            @endif
        </section>
        <h2>Accords en cours et en ligne</h2>
    @endif
    @forelse ($accords as $item)
        <article class="dossier">
            <h2>{{ $item->campus->institution->name }} · {{ $item->campus->displayName() }}</h2>
            <p>École nº {{ $item->campus->public_number ?? 'non attribué' }}</p>
            <x-version-accord :item="$item"/>
            @if ($item->note())
                <p><a href="{{ route('admin.accords.site', [$item->campus, $item->section]) }}">Ouvrir cet accord</a></p>
            @else
            <form method="post" action="{{ route('admin.accords.traiter',$item) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                @if ($item->status === 'soumis')
                    <p>Vérifiez la portée de l’accord et chaque valeur auprès du bon établissement.</p>
                    <button name="geste" value="verifier">Valider la vérification</button>
                @elseif ($item->status === 'verifie')
                    <button name="geste" value="publier">Publier cette version</button>
                @endif
                <details>
                    <summary>{{ $item->status === 'soumis' ? 'Refuser' : 'Retirer' }}</summary>
                    <label>Motif destiné à l’école <textarea name="motif" maxlength="300"></textarea></label>
                    <button name="geste" value="{{ $item->status === 'soumis' ? 'refuser' : 'retirer' }}" class="secondaire">Confirmer la décision</button>
                </details>
            </form>
            @endif
        </article>
    @empty
        <p>Aucune rubrique à contrôler.</p>
    @endforelse
    {{ $accords->links() }}
</x-mise-en-page>
