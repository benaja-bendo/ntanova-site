@php($nouveau = request()->routeIs('recuperation.edit'))
<x-layouts.espace :titre="$nouveau ? 'Nouveau mot de passe' : 'Mot de passe oublié'">
    <h1>{{ $nouveau ? 'Nouveau mot de passe' : 'Mot de passe oublié' }}</h1>
    @if ($nouveau)
        <p>Le code reçu par e-mail est valable 15 minutes. Un changement de mot de passe ferme toutes vos sessions et conserve la double vérification.</p>
    @else
        <p>Indiquez l’adresse de votre compte pour recevoir un code. Si vous utilisez uniquement Google, reconnectez-vous avec Google.</p>
    @endif
    @if ($errors->any())
        <p class="espace-erreur" role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="post" action="{{ route($nouveau ? 'recuperation.update' : 'recuperation.store') }}" class="espace-formulaire">
        @csrf
        <label for="courriel">Adresse e-mail</label>
        <input id="courriel" name="courriel" type="email" required autocomplete="username" value="{{ old('courriel') }}" maxlength="254">
        @if ($nouveau)
            <label for="code">Code reçu par e-mail</label>
            <input id="code" name="code" autocomplete="one-time-code" autocapitalize="none" required maxlength="32">
            <label for="mot_de_passe">Nouveau mot de passe</label>
            <small id="aide">Au moins 15 caractères, dans la limite de 72 octets. Les accents peuvent compter pour plusieurs octets.</small>
            <input id="mot_de_passe" name="mot_de_passe" type="password" autocomplete="new-password" aria-describedby="aide" required>
            <label for="confirmation">Confirmez le mot de passe</label>
            <input id="confirmation" name="mot_de_passe_confirmation" type="password" autocomplete="new-password" required>
        @endif
        <button type="submit">{{ $nouveau ? 'Changer mon mot de passe' : 'Recevoir un code' }}</button>
    </form>
    @if ($nouveau)
        <p><a href="{{ route('recuperation') }}">Demander un autre code après une minute</a></p>
    @else
        <p><a href="{{ route('recuperation.edit') }}">J’ai déjà un code</a></p>
    @endif
    <a href="{{ route('connexion') }}">Retour à la connexion</a>
</x-layouts.espace>
