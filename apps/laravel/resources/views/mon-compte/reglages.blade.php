@use('Illuminate\Validation\Rules\Password')
{{-- Le nom, l’adresse et le mot de passe partagent un groupe. Les codes de secours restent visibles pendant une modification. --}}
@php
    $refusProfil = $errors->getBag('updateProfileInformation');
    $ouvert = match (true) {
        $errors->getBag('updatePassword')->isNotEmpty() => 'mot-de-passe',
        $refusProfil->has('email') || $refusProfil->has('current_password') || $errors->has('adresse') => 'adresse',
        $refusProfil->has('name') => 'nom',
        default => null,
    };
    $adresseConfirmable = App\Support\Demonstration::adresseConfirmable();
    $minimum = Password::default()->appliedRules()['min'];
@endphp
<section class="co-groupe" aria-labelledby="identite">
    <h2 id="identite">Informations générales</h2>
    <div class="co-reglages">
        <x-reglage-compte name="reglages-compte" id="reglage-nom" titre="Nom" :valeur="$personne->name" :ouvert="$ouvert === 'nom'">
            <x-slot:avatar><x-ui.personne :compte="$personne"/></x-slot:avatar>
            <form method="POST" action="{{ route('user-profile-information.update') }}">
                @csrf
                @method('PUT')
                <label for="reglage-nom-champ">Nom</label>
                <input id="reglage-nom-champ" type="text" name="name" value="{{ $ouvert === 'nom' ? old('name') : $personne->name }}" required maxlength="255" autocomplete="name"
                    @error('name', 'updateProfileInformation') aria-invalid="true" aria-describedby="erreur-reglage-nom-champ" @enderror>
                <x-erreur champ="name" sac="updateProfileInformation" id="erreur-reglage-nom-champ" viser/>
                <button type="submit">Enregistrer mon nom</button>
            </form>
        </x-reglage-compte>
        <x-reglage-compte name="reglages-compte" id="reglage-adresse" titre="Adresse e-mail" icone="message" :ouvert="$ouvert === 'adresse'"
            :action="$adresseEnAttente ? 'À confirmer' : ($personne->password && $adresseConfirmable ? 'Modifier' : 'En savoir plus')">
            <x-slot:valeur>{{ $personne->email }}</x-slot:valeur>
            <x-erreur champ="adresse" viser/>
            @if (! $adresseConfirmable)
                <p>Le changement d’adresse sera disponible lorsque le site pourra envoyer un lien de confirmation.</p>
            @elseif ($personne->password)
                @if ($adresseEnAttente)
                    <x-ui.message>Si vous recevez un lien à l’adresse <strong>{{ $adresseEnAttente }}</strong>, ouvrez-le dans l’heure. Sinon, vérifiez l’adresse et les courriers indésirables.</x-ui.message>
                @endif
                <p>Continuez à vous connecter avec votre adresse actuelle jusqu’à confirmation de la nouvelle. Vous garderez vos accès aux écoles.</p>
                @if ($personne->google_subject)
                    <p>Après confirmation, connectez-vous avec la nouvelle adresse et votre mot de passe. Le bouton Google ne fonctionnera plus avec votre ancienne adresse.</p>
                @endif
                @if ($invitations->isNotEmpty())
                    <x-ui.message>Répondez à vos invitations avant de changer d’adresse. Elles restent liées à votre adresse actuelle.</x-ui.message>
                @endif
                @if (config('espaces.simulation'))
                    <x-ui.message>Essai local. Utilisez une adresse en @exemple.test.</x-ui.message>
                @endif
                <form method="POST" action="{{ route('user-profile-information.update') }}">
                    @csrf
                    @method('PUT')
                    <label for="reglage-adresse-champ">Nouvelle adresse e-mail</label>
                    <input id="reglage-adresse-champ" type="email" name="email" value="{{ $ouvert === 'adresse' ? old('email') : '' }}" required maxlength="255" autocomplete="email"
                        @error('email', 'updateProfileInformation') aria-invalid="true" aria-describedby="erreur-reglage-adresse-champ" @enderror>
                    <x-erreur champ="email" sac="updateProfileInformation" id="erreur-reglage-adresse-champ" viser/>
                    <label for="reglage-adresse-mot-de-passe">Mot de passe actuel</label>
                    <input id="reglage-adresse-mot-de-passe" type="password" name="current_password" required autocomplete="current-password"
                        @error('current_password', 'updateProfileInformation') aria-invalid="true" aria-describedby="erreur-reglage-adresse-mot-de-passe" @enderror>
                    <x-erreur champ="current_password" sac="updateProfileInformation" id="erreur-reglage-adresse-mot-de-passe" viser/>
                    <button type="submit">Envoyer le lien de confirmation</button>
                </form>
            @else
                @if (config('espaces.demonstration') && ! App\Support\Demonstration::courrielsPartent())
                    <p>Votre profil de test affiche une adresse fictive. Votre adresse Google reste privée.</p>
                @else
                    <p>Pour changer d’adresse, choisissez d’abord un mot de passe NTanova dans la rubrique Sécurité.</p>
                @endif
            @endif
        </x-reglage-compte>
    </div>
</section>
<section class="co-groupe" aria-labelledby="securite">
    <h2 id="securite">Sécurité</h2>
    <div class="co-reglages">
        <x-reglage-compte name="reglages-compte" id="reglage-mot-de-passe" titre="Mot de passe" icone="cle" :ouvert="$ouvert === 'mot-de-passe'"
            :valeur="$personne->password ? null : 'Connexion avec Google'" :action="$personne->password ? 'Modifier' : 'Voir l’aide'">
            @if ($personne->password)
                <p id="regles-mot-de-passe">Au moins {{ $minimum }} caractères. Vous resterez connecté sur cet appareil. Vos autres appareils seront déconnectés.@if ($administration) Pour revenir dans l’administration, reconnectez-vous avec votre nouveau mot de passe et votre code.@endif</p>
                <form method="POST" action="{{ route('user-password.update') }}">
                    @csrf
                    @method('PUT')
                    <label for="reglage-actuel">Mot de passe actuel</label>
                    <input id="reglage-actuel" type="password" name="current_password" required autocomplete="current-password"
                        @error('current_password', 'updatePassword') aria-invalid="true" aria-describedby="erreur-reglage-actuel" @enderror>
                    <x-erreur champ="current_password" sac="updatePassword" id="erreur-reglage-actuel" viser/>
                    <label for="reglage-nouveau">Nouveau mot de passe</label>
                    <input id="reglage-nouveau" type="password" name="password" required minlength="{{ $minimum }}" autocomplete="new-password"
                        @error('password', 'updatePassword') aria-invalid="true" aria-describedby="regles-mot-de-passe erreur-reglage-nouveau" @else aria-describedby="regles-mot-de-passe" @enderror>
                    <x-erreur champ="password" sac="updatePassword" id="erreur-reglage-nouveau" viser/>
                    <label for="reglage-confirmation">Confirmer le nouveau mot de passe</label>
                    <input id="reglage-confirmation" type="password" name="password_confirmation" required minlength="{{ $minimum }}" autocomplete="new-password">
                    <button type="submit">Changer mon mot de passe</button>
                </form>
            @else
                @if (! $adresseConfirmable)
                    <p>Vous entrez avec Google. L’ajout d’un mot de passe nécessite un lien par e-mail, indisponible pour le moment.</p>
                @elseif (config('espaces.demonstration') && ! App\Support\Demonstration::courrielsPartent())
                    <p>Vous entrez avec Google. Aucun e-mail de création de mot de passe ne part de ce site de test.</p>
                @else
                    <p>Vous entrez avec Google. Pour ajouter un mot de passe, déconnectez-vous et choisissez « Mot de passe oublié ? » à la connexion.</p>
                @endif
            @endif
        </x-reglage-compte>
        <x-reglage-compte id="reglage-double" titre="Double vérification" icone="bouclier" :ouvert="$ouvrirDouble"
            :action="$actif ? 'Gérer' : ($enAttente ? 'Continuer' : ($personne->password ? 'Configurer' : 'Voir l’aide'))">
            <x-slot:valeur>
                <span @class(['co-etat', 'co-active' => $actif])>
                    @if ($actif)<x-public.icone nom="coche"/>Activée
                    @elseif ($enAttente)À confirmer
                    @else Désactivée @endif
                </span>
            </x-slot:valeur>
            @include('mon-compte.double-verification')
        </x-reglage-compte>
        <x-reglage-compte id="reglage-sessions" titre="Autres appareils" icone="appareils" action="Gérer"
            valeur="Fermer les autres sessions" :ouvert="$errors->has('mot_de_passe_sessions')">
            <p>Vous resterez connecté ici. Sur les autres appareils, il faudra vous reconnecter.</p>
            <form method="POST" action="{{ route('mon-compte.sessions.fermer') }}">
                @csrf
                @if ($personne->password)
                    <label for="mot_de_passe_sessions">Mot de passe actuel</label>
                    <input id="mot_de_passe_sessions" type="password" name="mot_de_passe_sessions" required autocomplete="current-password"
                        @error('mot_de_passe_sessions', 'default') aria-invalid="true" aria-describedby="erreur-mot_de_passe_sessions" @enderror>
                    <x-erreur champ="mot_de_passe_sessions" id="erreur-mot_de_passe_sessions" viser/>
                @endif
                <button type="submit" class="secondaire">Fermer mes autres sessions</button>
            </form>
        </x-reglage-compte>
    </div>
</section>
