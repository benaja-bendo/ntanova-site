<x-mise-en-page titre="Relire les horaires">
    <a href="{{ route('admin') }}">Administration</a>
    @forelse ($propositions as $item)
        <article class="dossier">
            <h2>{{ $item->campus->institution->name }} · {{ $item->campus->displayName() }}</h2>
            <p>Horaires actuels · {{ $item::libelle($item->campus->shifts) }}</p>
            <x-proposition :item="$item"/>
            @if ($item->status === 'envoyee')
                <form method="POST" action="{{ route('admin.relecture.agir', $item) }}">@csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <label for="message-{{ $item->id }}">Question ou motif envoyé à l’école</label>
                    <textarea id="message-{{ $item->id }}" name="message" maxlength="500"></textarea>
                    <button name="geste" value="preciser">Demander une précision</button>
                    @if ($decision)
                        <button name="geste" value="refuser">Refuser</button>
                        <button name="geste" value="approuver">Approuver cette version</button>
                    @endif
                </form>
            @endif
        </article>
    @empty
        <p>Aucune correction à relire.</p>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
