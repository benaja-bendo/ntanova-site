<x-mise-en-page titre="Connexion">
    @if (config('espaces.simulation'))
        <p class="indication">Démonstration locale. Utilisez uniquement un compte fictif en @exemple.test.</p>
    @endif
    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        <x-erreur champ="email" />

        <label for="password">Mot de passe</label>
        <input id="password" type="password" name="password" required autocomplete="current-password">
        <x-erreur champ="password" />

        @unless(config('espaces.hotes'))
            <label><input type="checkbox" name="remember" value="1"> Rester connecté</label>
        @endunless

        <button type="submit">Se connecter</button>
    </form>
    @if (config('espaces.simulation'))
        <p><a class="lien-compte" href="{{ route('google.depart') }}">Simuler la connexion Google</a></p>
    @elseif (config('services.google.enabled'))
        <p><a href="{{ route('google.depart') }}">Continuer avec Google</a></p>
    @endif
    <nav>
        <a href="{{ route('password.request') }}">Mot de passe oublié ?</a><br>
        <a href="{{ route('register') }}">Créer un compte</a>
    </nav>
</x-mise-en-page>
