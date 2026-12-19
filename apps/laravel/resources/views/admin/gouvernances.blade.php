<x-mise-en-page titre="Directions et promoteurs">
    <a href="{{ route('admin') }}">Administration</a>
    <form method="get">
        <label>Établissement <input name="nom" maxlength="200" value="{{ $nom }}"></label>
        <button>Rechercher</button>
    </form>
    @forelse ($ecoles as $ecole)
        <a class="choix" href="{{ route('admin.gouvernance.voir',$ecole) }}">
            <strong>{{ $ecole->name }}</strong>
            <span>{{ $ecole->vacance ? 'Direction vacante' : 'Examiner les responsabilités' }}</span>
        </a>
    @empty
        <p>Aucun établissement trouvé.</p>
    @endforelse
    {{ $ecoles->links() }}
</x-mise-en-page>
