<x-mise-en-page :titre="$mandat->institution->name">
    <x-contexte :mandat="$mandat"/>
    @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
        <h2>Équipe</h2>
        <a class="choix" href="{{ route('equipe.index',$mandat) }}">Gérer l’équipe</a>
        <a class="choix" href="{{ route('fonctions.index', $mandat) }}">Adapter les fonctions</a>
        <a class="choix" href="{{ route('ecole.invitations.index', ['mandat' => $mandat->id]) }}">Inviter un gestionnaire de page</a>
    @endif
    @if ($sites->isNotEmpty())
        <h2>Pages de l’établissement</h2>
        @foreach ($sites as $site)
            <a class="choix" href="{{ route('horaires.fiche', [$mandat, $site]) }}"><strong>{{ $site->displayName() }}</strong><span>Horaires et suivi des propositions</span></a>
        @endforeach
    @else
        <p>Aucune page à gérer avec cette fonction.</p>
    @endif
</x-mise-en-page>
