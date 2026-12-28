@use('App\Actions\Identite\ChangerAdresse')
@use('Illuminate\Validation\Rules\Password')
{{-- Trois réglages, un seul ouvert à la fois. Après un refus, celui qui est en cause se rouvre. --}}
@php
    $refusProfil = $errors->getBag('updateProfileInformation');
    $ouvert = match (true) {
        $errors->getBag('updatePassword')->isNotEmpty() => 'mot-de-passe',
        $refusProfil->has('email') || $refusProfil->has('current_password') || $errors->has('adresse') => 'adresse',
        $refusProfil->has('name') => 'nom',
        default => null,
    };
    $minimum = Password::default()->appliedRules()['min'];
@endphp
<details class="dossier" name="reglages-compte" id="reglage-nom" @if ($ouvert === 'nom') open @endif>
    <summary>Changer mon nom</summary>
    <form method="POST" action="{{ route('user-profile-information.update') }}">
        @csrf
        @method('PUT')
        <label for="reglage-nom-champ">Nom</label>
        <input id="reglage-nom-champ" type="text" name="name" value="{{ $ouvert === 'nom' ? old('name') : $personne->name }}" required maxlength="255" autocomplete="name">
        <x-erreur champ="name" sac="updateProfileInformation" viser/>
        <button type="submit">Enregistrer mon nom</button>
    </form>
</details>
<details class="dossier" name="reglages-compte" id="reglage-adresse" @if ($ouvert === 'adresse') open @endif>
    <summary>Changer mon adresse e-mail</summary>
    @if ($personne->password)
        @if ($adresseEnAttente)
            <x-ui.message>En attente : <strong>{{ $adresseEnAttente }}</strong>. Si elle peut servir, un courrier y est parti : ouvrez son lien dans l’heure. Rien reçu ? Vérifiez l’adresse et les courriers indésirables, puis recommencez.</x-ui.message>
        @endif
        <p>Vous entrez aujourd’hui avec <strong>{{ $personne->email }}</strong>. Elle reste valable jusqu’à la confirmation de la nouvelle, puis elle n’ouvrira plus votre compte. Vos accès aux écoles ne changent pas.</p>
        @if ($personne->google_subject)
            <p>Le bouton Google ne reconnaît que l’adresse actuelle : ensuite, entrez avec la nouvelle adresse et votre mot de passe.</p>
        @endif
        @if ($invitations->isNotEmpty())
            <x-ui.message>Une invitation reçue à cette adresse y reste liée : répondez-y avant de changer.</x-ui.message>
        @endif
        @if (config('espaces.simulation'))
            <x-ui.message>Essai local. Utilisez une adresse en @exemple.test.</x-ui.message>
        @endif
        <form method="POST" action="{{ route('user-profile-information.update') }}">
            @csrf
            @method('PUT')
            <label for="reglage-adresse-champ">Nouvelle adresse e-mail</label>
            <input id="reglage-adresse-champ" type="email" name="email" value="{{ $ouvert === 'adresse' ? old('email') : '' }}" required maxlength="255" autocomplete="email">
            <x-erreur champ="email" sac="updateProfileInformation" viser/>
            <label for="reglage-adresse-mot-de-passe">Mot de passe actuel</label>
            <input id="reglage-adresse-mot-de-passe" type="password" name="current_password" required autocomplete="current-password">
            <x-erreur champ="current_password" sac="updateProfileInformation" viser/>
            <button type="submit">Envoyer le lien de confirmation</button>
        </form>
    @else
        @if (config('espaces.demonstration') && ! App\Support\Demonstration::courrielsPartent())
            <p>Votre profil de test affiche une adresse fictive. Votre adresse Google reste privée.</p>
        @else
            <p>Vous entrez avec Google, sans mot de passe. Pour changer d’adresse, il faut d’abord un mot de passe : déconnectez-vous, puis choisissez « Mot de passe oublié ? » sur la page de connexion.</p>
        @endif
    @endif
</details>
<details class="dossier" name="reglages-compte" id="reglage-mot-de-passe" @if ($ouvert === 'mot-de-passe') open @endif>
    <summary>{{ $personne->password ? 'Changer mon mot de passe' : 'Choisir un mot de passe' }}</summary>
    @if ($personne->password)
        <p id="regles-mot-de-passe">Au moins {{ $minimum }} caractères. Une courte phrase est plus facile à retenir. Vos autres appareils seront déconnectés, celui-ci reste ouvert.@if ($administration) L’administration vous redemandera ensuite votre connexion et votre code.@endif</p>
        <form method="POST" action="{{ route('user-password.update') }}">
            @csrf
            @method('PUT')
            <label for="reglage-actuel">Mot de passe actuel</label>
            <input id="reglage-actuel" type="password" name="current_password" required autocomplete="current-password">
            <x-erreur champ="current_password" sac="updatePassword" viser/>
            <label for="reglage-nouveau">Nouveau mot de passe</label>
            <input id="reglage-nouveau" type="password" name="password" required minlength="{{ $minimum }}" autocomplete="new-password" aria-describedby="regles-mot-de-passe">
            <x-erreur champ="password" sac="updatePassword" viser/>
            <label for="reglage-confirmation">Le même, encore une fois</label>
            <input id="reglage-confirmation" type="password" name="password_confirmation" required minlength="{{ $minimum }}" autocomplete="new-password">
            <button type="submit">Changer mon mot de passe</button>
        </form>
    @else
        @if (config('espaces.demonstration') && ! App\Support\Demonstration::courrielsPartent())
            <p>Vous entrez avec Google. Aucun e-mail de création de mot de passe ne part de ce site de test.</p>
        @else
            <p>Vous entrez avec Google : rien n’est à faire, vous pouvez continuer ainsi. Pour avoir aussi un mot de passe, déconnectez-vous, puis choisissez « Mot de passe oublié ? » sur la page de connexion.</p>
        @endif
    @endif
</details>
