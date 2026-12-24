@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Difficultés d’accès">
    @if ($direction)
        <x-contexte :mandat="$direction"/>
        <p><a class="lien-compte" href="{{ AdressesEcole::espace($direction) }}">Retour à mon espace école</a></p>
    @else
        <a href="{{ route('admin') }}">Administration</a>
    @endif
    <p>{{ \App\Models\AccessCase::FILES[$file] }}</p>
    @forelse ($demandes as $cas)
        <article class="dossier">
            <h2>{{ \App\Models\AccessCase::MOTIFS[$cas->topic] }}</h2>
            <p>Demandé le {{ $cas->created_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</p>
            @if ($direction)
                <p>{{ $cas->user->name }} · {{ $cas->campus->displayName() }}</p>
                <form method="post" action="{{ AdressesEcole::difficultesRepondre($direction, $cas) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $cas->revision }}">
                    <x-reponse-aide :cas="$cas"/>
                </form>
            @else
                <x-ui.ligne href="{{ route('aide.'.$file.'.consulter',$cas) }}">Examiner la demande</x-ui.ligne>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune difficulté en attente.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
</x-mise-en-page>
