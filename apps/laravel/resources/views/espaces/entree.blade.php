<x-mise-en-page :titre="$titre">
    <p>Vous êtes connecté avec le compte de <strong>{{ auth()->user()->name }}</strong>.</p>
    @if ($espace === 'ecole')
        <a class="choix" href="{{ route('mon-compte') }}">Mes établissements</a>
    @else
        <p>Votre accès relais est actif.</p>
    @endif
    <a class="lien-compte" href="{{ route('annuaire') }}/">Voir les écoles</a>
</x-mise-en-page>
