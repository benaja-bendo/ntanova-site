@if (! $personne->password && ! $personne->two_factor_secret)
    <p>Un mot de passe NTanova est nécessaire pour activer la double vérification.</p>
@elseif ($enAttente)
    <p>Scannez ce QR code avec votre application d’authentification, puis saisissez les six chiffres affichés.</p>
    <div class="co-qr">{!! $personne->twoFactorQrCodeSvg() !!}</div>
    <p>Pas de caméra ? Recopiez cette clé dans l’application.</p>
    <p><code>{{ decrypt($personne->two_factor_secret) }}</code></p>
    <form method="POST" action="{{ route('two-factor.confirm') }}">
        @csrf
        <label for="code">Code à 6 chiffres</label>
        <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required
            @error('code', 'confirmTwoFactorAuthentication') aria-invalid="true" aria-describedby="erreur-code" @enderror>
        <x-erreur champ="code" sac="confirmTwoFactorAuthentication" id="erreur-code" viser/>
        <button type="submit">Activer la double vérification</button>
    </form>
@elseif ($actif)
    <h3>Appareil de secours</h3>
    @if ($personne->backup_two_factor_secret)
        <p>Pour retirer un appareil, reconnectez-vous avec celui que vous gardez. Confirmez votre mot de passe dans les dix minutes.</p>
        <form method="POST" action="{{ route('appareil.perte') }}">@csrf
            <button>Conserver cet appareil et retirer l’autre</button>
        </form>
    @elseif ($secondAppareil)
        <p>Saisissez cette clé sur le deuxième appareil dans les cinq minutes.</p>
        <code>{{ decrypt(session('appareil.cle')) }}</code>
        <form method="POST" action="{{ route('appareil.confirmer') }}">@csrf
            <label for="confirmation">Code à six chiffres du deuxième appareil</label>
            <input type="text" name="code" id="confirmation" inputmode="numeric" autocomplete="one-time-code" required
                @error('code', 'default') aria-invalid="true" aria-describedby="erreur-confirmation" @enderror>
            <x-erreur champ="code" id="erreur-confirmation" viser/>
            <button>Confirmer cet appareil</button>
        </form>
    @else
        <p>Un deuxième appareil permet de vous connecter si vous perdez le premier. Pour l’ajouter, reconnectez-vous et confirmez votre mot de passe dans les dix minutes.</p>
        <form method="POST" action="{{ route('appareil.preparer') }}">@csrf
            <button>Ajouter un appareil de secours</button>
        </form>
    @endif
@else
    <p>À la connexion, vous devrez aussi saisir un code fourni par une application d’authentification sur votre téléphone.</p>
    <form method="POST" action="{{ route('two-factor.enable') }}">
        @csrf
        <button type="submit">Activer la double vérification</button>
    </form>
@endif

@if ($montrerCodes)
    <h3>Codes de secours</h3>
    <p>Gardez ces codes en lieu sûr. Si vous perdez votre téléphone, chacun permet de vous connecter une seule fois.</p>
    <ul class="co-codes">
        @foreach ($personne->recoveryCodes() as $codeDeSecours)
            <li><code>{{ $codeDeSecours }}</code></li>
        @endforeach
    </ul>
@endif

@if ($actif)
    <p>Générer de nouveaux codes annule les précédents.</p>
    <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
        @csrf
        <button type="submit" class="secondaire">Générer de nouveaux codes de secours</button>
    </form>
@endif

@if ($personne->two_factor_secret)
    <form method="POST" action="{{ route('two-factor.disable') }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="secondaire">{{ $actif ? 'Désactiver la double vérification' : 'Annuler l’activation' }}</button>
    </form>
@endif
