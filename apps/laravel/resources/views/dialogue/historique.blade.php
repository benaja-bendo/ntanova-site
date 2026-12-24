<x-mise-en-page titre="Mes messages aux écoles">
    <nav class="fil-ariane" aria-label="Fil d’Ariane">
        <a href="{{ route('mon-compte') }}">Mon compte</a>
        <span aria-hidden="true">›</span>
        <span aria-current="page">Mes messages aux écoles</span>
    </nav>
    @forelse ($messages as $message)
        <x-question-ecole :message="$message"/>
    @empty
        <x-ui.vide>Vous n’avez encore envoyé aucune question.</p>
        <p>Sur la page d’une école, choisissez « Poser une question à l’école » si le bouton apparaît.</x-ui.vide>
    @endforelse
    {{ $messages->links() }}
    <p>
        <a class="lien-compte" href="{{ route('mon-compte') }}">Retour à mon compte</a>
        ·
        <a class="lien-compte" href="{{ route('annuaire') }}/">Chercher une école ou une formation</a>
    </p>
</x-mise-en-page>
