@if (App\Support\Demonstration::courrielsPartent())
<x-acces titre="Mot de passe oublié" intro="Indiquez votre adresse e-mail : nous vous envoyons un lien pour choisir un nouveau mot de passe.">
    <form method="POST" action="{{ route('password.email') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" autofocus autocomplete="username"/>
        <button type="submit" class="bouton">Envoyer le lien</button>
    </form>
    <x-acces.courrier-local/>
    <p class="acces-suite"><a href="{{ route('login') }}">Retour à la connexion</a></p>
</x-acces>
@else
{{-- Aucun formulaire : il ne ferait rien, et la personne attendrait un e-mail qui ne viendra pas. --}}
<x-acces titre="Mot de passe oublié" :saisie="false">
    <p class="acces-note">Ce site n’envoie aucun e-mail pour le moment. Un mot de passe ne peut pas y être changé par un lien.</p>
    <p>Le mot de passe d’un compte d’essai se redemande à la personne qui vous l’a donné.</p>
    <p><a class="bouton" href="{{ route('login') }}">Retour à la connexion</a></p>
</x-acces>
@endif
