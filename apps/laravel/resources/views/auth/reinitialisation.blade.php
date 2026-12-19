<x-mise-en-page titre="Nouveau mot de passe">
    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}" required autocomplete="username">
        <x-erreur champ="email" />

        <label for="password">Nouveau mot de passe</label>
        <input id="password" type="password" name="password" required autofocus autocomplete="new-password">
        <x-erreur champ="password" />

        <label for="password_confirmation">Confirmer le mot de passe</label>
        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">

        <button type="submit">Changer le mot de passe</button>
    </form>
</x-mise-en-page>
