<x-acces titre="Confirmez votre mot de passe" intro="Cette action demande de saisir à nouveau votre mot de passe." :saisie="false">
    <form method="POST" action="{{ route('password.confirm.store') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="password" libelle="Mot de passe" type="password" autofocus autocomplete="current-password"/>
        <button type="submit" class="bouton">Confirmer</button>
    </form>
    <p class="acces-suite"><a href="{{ route('mon-compte') }}">Annuler et revenir à Mon compte</a></p>
</x-acces>
