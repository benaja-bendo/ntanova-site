<x-layouts.espace titre="Vérifier le nouvel appareil">
    <h1>Vérifier le nouvel appareil</h1>
    <p>Dans votre application d’authentification, choisissez la saisie manuelle d’une clé. Nommez le compte NTanova · {{ $courriel }} et choisissez un code basé sur l’heure.</p>
    <p>Gardez cette clé secrète. Elle permet de générer vos codes.</p>
    <p><code>{{ $secret }}</code></p>
    <form method="post" action="{{ route('appareils.store') }}" class="espace-formulaire">
        @csrf
        <label for="code">Code à six chiffres du nouvel appareil</label>
        <input name="code" id="code" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code">
        <button type="submit">Confirmer et me déconnecter</button>
    </form>
    <a href="{{ route('appareils') }}">Annuler</a>
</x-layouts.espace>
