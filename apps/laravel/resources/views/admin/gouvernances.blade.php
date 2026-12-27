@use('App\Support\Demandes\Place')
<x-mise-en-page titre="Directions et promoteurs" :retour="Place::versATraiter()">
    <p class="indication">Qui dirige chaque école. Le promoteur est la personne à qui l’école appartient : il choisit la direction.</p>
    <search>
        <form method="get" aria-label="Chercher une école">
            <x-ui.champ nom="nom" libelle="Nom de l’école" type="search" maxlength="200" :value="$nom"/>
            <x-ui.bouton>Chercher</x-ui.bouton>
        </form>
    </search>
    @if ($ecoles->isEmpty())
        <x-ui.vide>Aucune école trouvée.</x-ui.vide>
    @else
        <ul class="lignes-relais">
            @foreach ($ecoles as $ecole)
                @php($directions = $ecole->memberships)
                <li><a href="{{ route('admin.gouvernance.voir', $ecole) }}"><span><strong>{{ $ecole->nomEtLieux() }}</strong>
                    @if ($ecole->desaccord)<x-ui.etat ton="urgent">Désaccord ouvert</x-ui.etat>@endif
                    <span class="indication">
                        @if ($ecole->vacance)Direction vacante{{ $directions->isEmpty() ? '' : ' sur un lieu · ' }}@endif
                        @if ($directions->isNotEmpty())Direction : {{ $directions->take(3)->map(fn ($un) => $un->user->name.($un->campus ? ' ('.$un->campus->displayName().')' : ''))->implode(', ') }}{{ $directions->count() > 3 ? ' et '.($directions->count() - 3).' de plus' : '' }}
                        @elseif (! $ecole->vacance)Personne n’a encore été nommé @endif
                    </span></span></a></li>
            @endforeach
        </ul>
    @endif
    {{ $ecoles->links() }}
</x-mise-en-page>
