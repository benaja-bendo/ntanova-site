<x-mise-en-page titre="Relire les horaires">
    <a href="{{ route('admin') }}">Administration</a>
    @forelse ($propositions as $item)
        @php
            $conflit = app(\App\Actions\Pages\ElementHoraires::class)->conflit($item, $item->campus);
            $peutPreciser = in_array($item->status, ['envoyee', 'acceptee'], true);
        @endphp
        <article class="dossier">
            <h2>{{ $item->campus->institution->name }} · {{ $item->campus->displayName() }}</h2>
            <x-proposition :item="$item" :site="$item->campus" :refuser="$decision" :preciser="$peutPreciser"/>
            @if ($publication && $item->status === 'acceptee' && ! $conflit)
                <x-publier-horaires :item="$item"/>
            @endif
            @if ($decision || $peutPreciser)
                <form method="POST" action="{{ route('admin.relecture.agir', $item) }}">@csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <label for="message-{{ $item->id }}">Question ou motif envoyé à l’école</label>
                    <textarea id="message-{{ $item->id }}" name="message" maxlength="500"></textarea>
                    @if ($peutPreciser)
                        <button name="geste" value="preciser" class="secondaire">Demander une précision</button>
                    @endif
                    @if ($decision)
                        <button name="geste" value="refuser">Refuser</button>
                        @if ($item->status === 'envoyee' && ! $conflit)
                            <button name="geste" value="approuver">Approuver cette version</button>
                        @endif
                    @endif
                </form>
            @endif
        </article>
    @empty
        <p>Aucun horaire à relire.</p>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
