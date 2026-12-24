<x-mise-en-page titre="Confirmez votre mot de passe">
    <p>Cette action demande de saisir à nouveau votre mot de passe.</p>
    <form method="POST" action="{{ route('password.confirm.store') }}" data-sans-garde>
        @csrf
        <label for="password">Mot de passe</label>
        <input id="password" type="password" name="password" required autofocus autocomplete="current-password">
        <x-erreur champ="password" />
        <button type="submit">Confirmer</button>
    </form>
</x-mise-en-page>
