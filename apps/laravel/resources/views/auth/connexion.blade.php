<x-mise-en-page titre="Connexion">
    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        <x-erreur champ="email" />

        <label for="password">Mot de passe</label>
        <input id="password" type="password" name="password" required autocomplete="current-password">
        <x-erreur champ="password" />

        <label><input type="checkbox" name="remember" value="1"> Rester connecté</label>

        <button type="submit">Se connecter</button>
    </form>
    @if (config('services.google.enabled'))
        <p><a href="{{ route('google.depart') }}">Continuer avec Google</a></p>
    @endif
    <nav>
        <a href="{{ route('password.request') }}">Mot de passe oublié ?</a><br>
        <a href="{{ route('register') }}">Créer un compte</a>
    </nav>
</x-mise-en-page>
