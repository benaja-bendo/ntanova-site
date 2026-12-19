<x-mise-en-page titre="Identifier les écoles">
    <p><a href="{{ route('admin') }}">Administration</a></p>
    <details @if ($errors->any()) open @endif>
        <summary>Ajouter une école</summary>
        <x-signaler :envoi="$envoi" :interne="true"/>
    </details>
    <h2>À examiner</h2>
    @forelse ($signalements as $item)
        <a class="choix" href="{{ route('admin.signalements.examiner',$item) }}">
            <strong>{{ $item->school_name }} · {{ $item->city ?? 'Localité à préciser' }}</strong>
            <span>{{ $item::SOURCES[$item->origin] }} · {{ $item::ETATS[$item->status] }}</span>
        </a>
    @empty
        <p>Aucun signalement en attente.</p>
    @endforelse
    {{ $signalements->links() }}
</x-mise-en-page>
