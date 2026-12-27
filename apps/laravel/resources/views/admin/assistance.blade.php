@use('App\Support\Demandes\Place')
@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" :titre="$direction ? 'Difficultés d’accès' : ($file === 'acces' ? 'Demandes d’aide transmises' : 'Demandes d’aide')"
    :retour="$direction ? ['adresse' => AdressesEcole::espace($direction), 'libelle' => 'Mon espace école'] : Place::versATraiter()">
    @if ($direction)
        <x-contexte :mandat="$direction"/>
    @endif
    <p class="indication">{{ ['direction' => 'Les personnes de l’école qui n’arrivent pas à entrer.', 'acces' => 'Ce que l’aide aux comptes ne peut pas régler seule : un rôle, une école, une direction.', 'assistance' => 'Des personnes qui n’arrivent pas à entrer, ou qui veulent partir. Tu réponds sans voir leur école de l’intérieur.'][$file] }}</p>
    @if (! $nommer && $demandes->isNotEmpty())<p class="indication">{{ \App\Models\AccessCase::NOM_CACHE }}</p>@endif
    @forelse ($demandes as $cas)
        <article class="dossier">
            <h2>{{ \App\Models\AccessCase::MOTIFS[$cas->topic] }}</h2>
            <p>@if ($nommer && ! $direction)<strong>{{ $cas->user->name }}</strong> · @endif{{ $nommer && ! $direction ? 'demandé' : 'Demandé' }} le {{ $cas->created_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</p>
            @if ($direction)
                <p>{{ $cas->user->name }} · {{ $cas->campus->displayName() }}</p>
                <form method="post" action="{{ AdressesEcole::difficultesRepondre($direction, $cas) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $cas->revision }}">
                    <x-reponse-aide :cas="$cas"/>
                </form>
            @else
                <x-ui.ligne href="{{ route('aide.'.$file.'.consulter',$cas) }}">Voir la demande et répondre</x-ui.ligne>
            @endif
        </article>
    @empty
        <x-ui.vide>{{ $direction ? 'Aucune difficulté en attente.' : 'Personne n’attend d’aide.' }}</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
</x-mise-en-page>
