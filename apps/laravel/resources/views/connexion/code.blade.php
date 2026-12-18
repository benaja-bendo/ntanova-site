<x-layouts.espace titre="Code de vérification">
    <h1>Code de vérification</h1>
    <p>Ouvrez votre application d’authentification et saisissez le code à six chiffres de NTanova.</p>

    <form method="post" action="{{ route('connexion.code.store') }}" class="espace-formulaire" novalidate>
        @csrf
        @if (count($identite->secondsFacteurs) > 1)
            <fieldset>
                <legend>Avec quel appareil ?</legend>
                @foreach ($identite->secondsFacteurs as $id => $nom)
                    <label><input type="radio" name="facteur" value="{{ $id }}" @checked(old('facteur', array_key_first($identite->secondsFacteurs)) === $id)> {{ $nom }}</label>
                @endforeach
            </fieldset>
        @endif
        <label for="code">Code</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required
               @error('code') aria-invalid="true" aria-describedby="code-erreur" @enderror>
        @error('code')
            <p class="espace-erreur" id="code-erreur">{{ $message }}</p>
        @enderror
        <button type="submit">Vérifier</button>
    </form>

    @if (config('ntanova.comptes.pilote') === 'laravel')
        <p>Appareil perdu ? Utilisez votre appareil de secours puis remplacez celui que vous avez perdu dans Mon compte. Si vous n’avez plus accès à aucun appareil, contactez NTanova pour une vérification d’identité. Changer votre mot de passe ne retire aucun appareil.</p>
    @endif
    <form method="post" action="{{ route('deconnexion') }}">
        @csrf
        <button type="submit" class="espace-lien">Se déconnecter</button>
    </form>
</x-layouts.espace>
