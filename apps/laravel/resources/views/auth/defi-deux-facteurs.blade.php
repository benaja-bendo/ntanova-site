<x-mise-en-page titre="Double vérification">
    <form method="POST" action="{{ route('two-factor.login.store') }}" data-sans-garde>
        @csrf
        <label for="appareil">Appareil utilisé</label>
        <select name="appareil" id="appareil"><option value="principal">Principal</option><option value="secours">De secours</option></select>
        <label for="code">Code de l’application d’authentification</label>
        <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus>
        <x-erreur champ="code" />
        <button type="submit">Valider</button>
    </form>

    <p>Vous n’avez plus votre téléphone ? Utilisez un code de secours.</p>
    <form method="POST" action="{{ route('two-factor.login.store') }}" data-sans-garde>
        @csrf
        <label for="recovery_code">Code de secours</label>
        <input id="recovery_code" type="text" name="recovery_code" autocomplete="off">
        <x-erreur champ="recovery_code" />
        <button type="submit">Valider avec le code de secours</button>
    </form>

    <p><a class="lien-compte" href="{{ route('login') }}">Utiliser un autre compte</a></p>
</x-mise-en-page>
