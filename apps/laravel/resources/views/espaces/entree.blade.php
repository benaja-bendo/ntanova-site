<x-mise-en-page :titre="$titre">
    <p>Utilisez votre compte personnel NTanova. Vous retrouverez cet espace après la connexion.</p>
    <a class="choix" href="{{ route('acces.espace', $espace) }}">Continuer avec NTanova</a>
    <a class="lien-compte" href="{{ route('annuaire') }}/">Voir les écoles</a>
</x-mise-en-page>
