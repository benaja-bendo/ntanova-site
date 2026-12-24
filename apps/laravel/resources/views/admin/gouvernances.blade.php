<x-mise-en-page titre="Directions et promoteurs">
    <a href="{{ route('admin') }}">Administration</a>
    <form method="get">
        <label>Établissement <input name="nom" maxlength="200" value="{{ $nom }}"></label>
        <button>Rechercher</button>
    </form>
    @forelse ($ecoles as $ecole)
        <x-ui.ligne href="{{ route('admin.gouvernance.voir',$ecole) }}">
            <strong>{{ $ecole->name }}</strong>
            <span>{{ $ecole->vacance ? 'Direction vacante' : 'Examiner les responsabilités' }}</span>
        </x-ui.ligne>
    @empty
        <x-ui.vide>Aucun établissement trouvé.</x-ui.vide>
    @endforelse
    {{ $ecoles->links() }}
</x-mise-en-page>
