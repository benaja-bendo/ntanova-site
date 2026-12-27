<x-mise-en-page titre="Connexion">
    @if (config('espaces.simulation'))
        <p class="indication">Démonstration locale. Utilisez uniquement un compte fictif en @exemple.test.</p>
    @endif
    @if ($question)
        <x-question-en-cours :question="$question"/>
        <p><x-ui.bouton href="{{ route('register') }}">Créer un compte</x-ui.bouton></p>
        <h2>J’ai déjà un compte</h2>
    @endif
    <form method="POST" action="{{ route('login.store') }}" data-sans-garde>
        @csrf
        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required @if (! $question || $errors->any()) autofocus @endif autocomplete="username">
        <x-erreur champ="email" />

        <label for="password">Mot de passe</label>
        <input id="password" type="password" name="password" required autocomplete="current-password">
        <x-erreur champ="password" />

        <label><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Rester connecté (30&nbsp;jours)</label>
        <p class="indication">Option réservée aux visiteurs, écoles et relais (évitez-la sur un appareil partagé). L’administration reste limitée à 2&nbsp;heures avec double vérification.</p>

        <button type="submit">Se connecter</button>
    </form>
    @if (config('espaces.simulation'))
        <p><a class="lien-compte" href="{{ route('google.depart') }}">Simuler la connexion Google</a></p>
    @elseif (config('services.google.enabled'))
        <p><a class="lien-compte" href="{{ route('google.depart') }}">Continuer avec Google</a></p>
    @endif
    <nav>
        <a href="{{ route('password.request') }}">Mot de passe oublié ?</a>
        @unless ($question)<br><a href="{{ route('register') }}">Créer un compte</a>@endunless
    </nav>
</x-mise-en-page>
