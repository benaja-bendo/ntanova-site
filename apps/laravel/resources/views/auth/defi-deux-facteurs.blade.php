<x-acces titre="Double vérification" intro="Votre mot de passe est bon. Il reste un code à donner." :saisie="false">
    <form method="POST" action="{{ route('two-factor.login.store') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="code" libelle="Code de l’application d’authentification" :required="false" inputmode="numeric" autocomplete="one-time-code" autofocus/>
        <label for="appareil">Appareil utilisé</label>
        <select name="appareil" id="appareil"><option value="principal">Principal</option><option value="secours">De secours</option></select>
        <button type="submit" class="bouton">Valider</button>
    </form>
    <details @if($errors->has('recovery_code')) open @endif>
        <summary>Je n’ai plus mon téléphone</summary>
        <form method="POST" action="{{ route('two-factor.login.store') }}" data-sans-garde>
            @csrf
            <x-acces.champ nom="recovery_code" libelle="Code de secours" :required="false" autocomplete="off" autocapitalize="none" spellcheck="false"/>
            <button type="submit" class="bouton secondaire">Valider avec le code de secours</button>
        </form>
    </details>
    @if($interne)<p class="note">L’administration demande une nouvelle connexion après 2&nbsp;heures.</p>@endif
    <p class="acces-suite"><a href="{{ route('login') }}">Utiliser un autre compte</a></p>
</x-acces>
