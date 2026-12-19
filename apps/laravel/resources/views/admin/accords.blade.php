<x-mise-en-page titre="Accords de publication">
    <p><a href="{{ route('admin') }}">Administration</a></p>
    @forelse ($accords as $item)
        <article class="dossier">
            <h2>{{ $item->campus->institution->name }} · {{ $item->campus->displayName() }}</h2>
            <p>École nº {{ $item->campus->public_number ?? 'non attribué' }}</p>
            <x-version-accord :item="$item"/>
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
        </article>
    @empty
        <p>Aucune rubrique à contrôler.</p>
    @endforelse
    {{ $accords->links() }}
</x-mise-en-page>
