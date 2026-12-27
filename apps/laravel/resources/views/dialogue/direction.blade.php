@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" titre="Questions reçues" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat"/>
    @php($groupes = $messages->getCollection()->groupBy(fn ($m) => $m->estClos() ? 'Échanges terminés' : ($m->peutRepondreEcole() ? 'À répondre' : 'Vous avez répondu')))
    @if ($messages->isNotEmpty() && ! $groupes->has('À répondre') && $messages->onFirstPage())
        <x-ui.vide>Aucune question n’attend votre réponse.</x-ui.vide>
    @endif
    @forelse ($groupes as $titre => $fils)
        <h2>{{ $titre }}</h2>
        @foreach ($fils as $message)
            <x-question-ecole :message="$message" :mandat="$mandat" :lieu="$plusieursLieux"/>
        @endforeach
    @empty
        <x-ui.vide>Vous n’avez reçu aucune question pour le moment.</x-ui.vide>
    @endforelse
    {{ $messages->links() }}
</x-mise-en-page>
