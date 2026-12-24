<x-mise-en-page titre="Identifier les écoles">
    <p><a href="{{ route('admin') }}">Administration</a></p>
    @if (session('suite'))
        @php([$geste, $adresse] = session('suite'))
        <p class="ma-page-barre"><x-ui.bouton href="{{ $adresse }}">{{ $geste }}</x-ui.bouton></p>
    @endif
    <details @if ($errors->any()) open @endif>
        <summary>Ajouter une école</summary>
        <x-signaler :envoi="$envoi" :interne="true"/>
    </details>
    <h2>À examiner</h2>
    @forelse ($signalements as $item)
        <x-ui.ligne href="{{ route('admin.signalements.examiner',$item) }}">
            <strong>{{ $item->school_name }} · {{ $item->city ?? 'Localité à préciser' }}</strong>
            <span>{{ $item::SOURCES[$item->origin] }} · {{ $item::ETATS[$item->status] }}</span>
        </x-ui.ligne>
    @empty
        <x-ui.vide>Aucun signalement en attente.</x-ui.vide>
    @endforelse
    {{ $signalements->links() }}
</x-mise-en-page>
