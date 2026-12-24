<x-mise-en-page titre="Créer un compte">
    @if ($question)
        <x-question-en-cours :question="$question"/>
    @else
        <p>Un même compte vous permet de retrouver vos écoles et vos demandes. Chaque accès est accordé séparément.</p>
    @endif
    @if (config('espaces.simulation'))
        <x-ui.message>Essai local. Utilisez un nom fictif et une adresse en @exemple.test.</x-ui.message>
    @endif
    <form method="POST" action="{{ route('register.store') }}" data-sans-garde>
        @csrf
        <label for="name">Nom</label>
        <input id="name" type="text" name="name" value="{{ old('name') }}" required autofocus autocomplete="name">
        <x-erreur champ="name" />

        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
        <x-erreur champ="email" />

        <label for="password">Mot de passe</label>
        <input id="password" type="password" name="password" required autocomplete="new-password">
        <x-erreur champ="password" />

        <label for="password_confirmation">Confirmer le mot de passe</label>
        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">

        <button type="submit">Créer mon compte</button>
    </form>
    <nav><a href="{{ route('login') }}">J’ai déjà un compte</a></nav>
</x-mise-en-page>
