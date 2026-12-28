<x-acces :titre="$question ? 'Poser votre question' : 'Se connecter'" :intro="$question || $demande ? null : 'Retrouvez vos messages, vos demandes et vos écoles.'">
    @if ($question)
        <x-question-en-cours :question="$question"/>
        <p><a class="bouton" href="{{ route('register') }}">Créer un compte</a></p>
        <h2>J’ai déjà un compte</h2>
    @elseif ($demande)
        <x-acces.representation :ecole="$demande['ecole']"/>
    @endif
    <x-acces.google/>
    <form method="POST" action="{{ route('login.store') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" :autofocus="! $question || $errors->any()" autocomplete="username"/>
        <x-acces.champ nom="password" libelle="Mot de passe" type="password" autocomplete="current-password"/>
        <p class="acces-oubli"><a href="{{ route('password.request') }}">Mot de passe oublié ?</a></p>
        <label class="acces-case"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> <span>Rester connecté 30&nbsp;jours<small>À éviter sur un téléphone partagé.</small></span></label>
        <button type="submit" class="bouton" data-patience="Connexion en cours…">Se connecter</button>
    </form>
    @if ($question)
        <p class="acces-suite"><a href="{{ $question['page'] }}">Revenir à la page de l’école</a></p>
    @else
        <p class="acces-suite">Première visite ? <a href="{{ route('register') }}">Créer un compte</a></p>
    @endif
</x-acces>
