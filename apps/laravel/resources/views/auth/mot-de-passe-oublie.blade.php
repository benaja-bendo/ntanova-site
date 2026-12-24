<x-mise-en-page titre="Mot de passe oublié">
    <p>Indiquez votre adresse e-mail : nous vous envoyons un lien pour choisir un nouveau mot de passe.</p>
    <form method="POST" action="{{ route('password.email') }}" data-sans-garde>
        @csrf
        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        <x-erreur champ="email" />

        <button type="submit">Envoyer le lien</button>
    </form>
    <nav><a href="{{ route('login') }}">Retour à la connexion</a></nav>
    @if (config('espaces.simulation'))
        <p><x-ui.ligne target="_blank" rel="noopener" href="{{ route('simulation.courrier') }}">Ouvrir le courrier local <span>Simulation sur ce Mac, dans un nouvel onglet</span></x-ui.ligne></p>
    @endif
</x-mise-en-page>
