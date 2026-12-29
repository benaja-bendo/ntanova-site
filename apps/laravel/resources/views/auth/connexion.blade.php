@php($pro = (bool) ($espaceEcole ?? false))
<x-acces
    :espace-ecole="$pro"
    :titre="$question ? 'Poser votre question' : ($pro ? 'Mon compte NTanova' : 'Se connecter')"
    :intro="$question || $demande || $pro ? null : 'Retrouvez vos messages et vos écoles.'">
    <x-acces.essai/>
    @if ($question)
        <x-question-en-cours :question="$question"/>
    @elseif ($demande)
        <x-acces.representation :ecole="$demande['ecole']"/>
    @endif
    <x-acces.google/>
    <form method="POST" action="{{ route('login.store') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" :autofocus="$errors->has('email') || (! $question && ! $demande && ! App\Actions\Fortify\CompteGoogle::disponible())" autocomplete="username"/>
        <x-acces.champ nom="password" libelle="Mot de passe" type="password" autocomplete="current-password"/>
        <p class="acces-oubli"><a href="{{ $pro ? route('password.request', ['espace' => 'ecole']) : route('password.request') }}">Mot de passe oublié ?</a></p>
        <label class="acces-case"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> <span>Rester connecté</span></label>
        <button type="submit" class="bouton" data-patience="Connexion en cours…">Se connecter</button>
    </form>
    @if ($pro)
        <nav class="pro-liens" aria-label="Première connexion">
            <a href="{{ route('register', ['espace' => 'ecole']) }}">Créer un compte</a>
            <a href="{{ route('representation.index') }}">Je représente une école</a>
        </nav>
    @else
        <p class="acces-suite">Première visite ? <a href="{{ route('register') }}">Créer un compte</a></p>
    @endif
    @if ($question)
        <p class="acces-suite"><a href="{{ $question['page'] }}">Revenir à la page de l’école</a></p>
    @endif
</x-acces>
