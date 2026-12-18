<x-layouts.espace titre="Se connecter">
    <h1>Se connecter</h1>
    <p>Avec le compte NTanova que vous utilisez déjà : la même adresse, le même mot de passe.</p>

    <form method="post" action="{{ route('connexion.store') }}" class="espace-formulaire" novalidate>
        @csrf
        <label for="courriel">Adresse e-mail</label>
        <input id="courriel" name="courriel" type="email" autocomplete="username" required maxlength="254"
               value="{{ old('courriel') }}" @error('courriel') aria-invalid="true" aria-describedby="courriel-erreur" @enderror>
        @error('courriel')
            <p class="espace-erreur" id="courriel-erreur">{{ $message }}</p>
        @enderror

        <label for="mot_de_passe">Mot de passe</label>
        <input id="mot_de_passe" name="mot_de_passe" type="password" autocomplete="current-password" required maxlength="200"
               @error('mot_de_passe') aria-invalid="true" aria-describedby="mot-de-passe-erreur" @enderror>
        @error('mot_de_passe')
            <p class="espace-erreur" id="mot-de-passe-erreur">{{ $message }}</p>
        @enderror

        <button type="submit">Se connecter</button>
    </form>
    @if (config('ntanova.comptes.pilote') === 'laravel')
        <p><a href="{{ route('recuperation') }}">Mot de passe oublié ?</a></p>
        @if (config('services.google.client_id') && config('services.google.client_secret'))
            <p><a href="{{ route('google') }}">Continuer avec Google</a></p>
        @endif
    @else
        <p class="espace-note">La connexion avec Google reste, pour l’instant, sur l’espace actuel.</p>
    @endif
</x-layouts.espace>
