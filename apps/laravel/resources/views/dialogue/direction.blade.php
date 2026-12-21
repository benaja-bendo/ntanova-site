<x-mise-en-page titre="Questions des visiteurs" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat"/>
    @forelse ($messages as $message)
        <x-question-ecole :message="$message" :mandat="$mandat"/>
    @empty
        <p>Vous n’avez reçu aucune question pour le moment.</p>
    @endforelse
    {{ $messages->links() }}
    <a class="lien-compte" href="{{ route('ecole.espace', $mandat) }}">Revenir à mon espace école</a>
</x-mise-en-page>
