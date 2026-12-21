<x-mise-en-page titre="Mes messages aux écoles">
    @forelse ($messages as $message)
        <x-question-ecole :message="$message"/>
    @empty
        <p>Vous n’avez encore envoyé aucune question.</p>
        <p>Sur la page d’une école, choisissez « Poser une question à l’école » si le bouton apparaît.</p>
    @endforelse
    {{ $messages->links() }}
    <a class="lien-compte" href="{{ route('annuaire') }}/">Chercher une école ou une formation</a>
</x-mise-en-page>
