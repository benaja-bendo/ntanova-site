@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$mandat" titre="Questions reçues" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat"/>
    @forelse ($messages as $message)
        <x-question-ecole :message="$message" :mandat="$mandat"/>
    @empty
        <x-ui.vide>Vous n’avez reçu aucune question pour le moment.</x-ui.vide>
    @endforelse
    {{ $messages->links() }}
    <a class="lien-compte" href="{{ AdressesEcole::espace($mandat) }}">Revenir à mon espace école</a>
</x-mise-en-page>
