@php($pro = (bool) ($espaceEcole ?? false))
@php($versConnexion = $pro ? route('login', ['espace' => 'ecole']) : route('login'))
@if (App\Support\Demonstration::courrielsPartent())
<x-acces :espace-ecole="$pro" titre="Mot de passe oublié" intro="Recevez par e-mail un lien pour changer votre mot de passe.">
    <form method="POST" action="{{ route('password.email') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" autofocus autocomplete="username"/>
        <button type="submit" class="bouton">Envoyer le lien</button>
    </form>
    <x-acces.courrier-local/>
    <p class="acces-suite"><a href="{{ $versConnexion }}">Retour à la connexion</a></p>
</x-acces>
@else
{{-- Aucun formulaire : il ne ferait rien, et la personne attendrait un e-mail qui ne viendra pas. --}}
<x-acces :espace-ecole="$pro" titre="Mot de passe oublié" :saisie="false">
    <p class="acces-note">Ce site n’envoie aucun e-mail pour le moment. Un mot de passe ne peut pas y être changé par un lien.</p>
    <p>Le mot de passe d’un compte d’essai se redemande à la personne qui vous l’a donné.</p>
    <p><a class="bouton" href="{{ $versConnexion }}">Retour à la connexion</a></p>
</x-acces>
@endif
