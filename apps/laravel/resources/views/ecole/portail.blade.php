<x-acces espace-ecole portail titre="Accéder à mon espace">
    <a class="bouton" href="{{ route('ecole.connexion') }}">Se connecter</a>
    <p class="pro-invitation">Votre école vous a envoyé une invitation&nbsp;? Utilisez l’adresse e-mail où vous l’avez reçue.</p>
    <p class="acces-suite"><a href="{{ route('representation.index') }}">Je représente une école</a></p>
</x-acces>
