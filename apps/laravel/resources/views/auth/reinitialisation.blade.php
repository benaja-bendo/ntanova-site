<x-acces titre="Nouveau mot de passe">
    <form method="POST" action="{{ route('password.update') }}" data-sans-garde>
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" autocomplete="username"/>
        <x-acces.champ nom="password" libelle="Nouveau mot de passe" type="password" autofocus autocomplete="new-password"/>
        <x-acces.champ nom="password_confirmation" libelle="Confirmer le mot de passe" type="password" autocomplete="new-password"/>
        <button type="submit" class="bouton">Changer le mot de passe</button>
    </form>
    <p class="acces-suite">Le lien ne marche plus ? <a href="{{ route('password.request') }}">Demander un nouveau lien</a></p>
</x-acces>
