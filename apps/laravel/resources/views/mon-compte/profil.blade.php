@php
    $enAttente = $personne->two_factor_secret && ! $personne->two_factor_confirmed_at;
    $actif = $personne->two_factor_secret && $personne->two_factor_confirmed_at;
    $montrerCodes = $enAttente || in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);
@endphp
<x-mise-en-page titre="Profil et sécurité">
    <p><strong>{{ $personne->name }}</strong><br>{{ $personne->email }}</p>
    @include('mon-compte.reglages')

    <h2 id="securite">Sécurité</h2>
    <x-ui.bloc>
        <h3>Autres appareils connectés</h3>
        <p>En cas de perte d’appareil ou de connexion sur un ordinateur partagé, fermez toutes vos autres sessions sans quitter cet appareil.</p>
        <form method="POST" action="{{ route('mon-compte.sessions.fermer') }}">
            @csrf
            @if ($personne->password)
                <label for="mot_de_passe_sessions">Mot de passe actuel</label>
                <input id="mot_de_passe_sessions" type="password" name="mot_de_passe_sessions" required autocomplete="current-password">
                <x-erreur champ="mot_de_passe_sessions" />
            @endif
            <button type="submit" class="secondaire">Fermer mes autres sessions</button>
        </form>
    </x-ui.bloc>
    @if (config('espaces.hotes'))
        <p>La déconnexion ferme le site, l’école et l’espace relais dans ce navigateur. Les autres appareils restent connectés.</p>
    @endif

    @if (! $personne->password)
        @if (config('espaces.demonstration') && ! App\Support\Demonstration::courrielsPartent())
            <p>La double vérification nécessite un mot de passe. Le profil Google de démonstration n’en a pas.</p>
        @else
            <p>Pour configurer la double vérification, il faut d’abord un mot de passe : déconnectez-vous, puis choisissez « Mot de passe oublié ? » sur la page de connexion.</p>
        @endif
    @endif
    @if ($enAttente)
        <p>Scannez ce code avec une application d’authentification, puis saisissez le code qu’elle affiche.</p>
        <div>{!! $personne->twoFactorQrCodeSvg() !!}</div>
        <p>Pas de caméra ? Saisissez cette clé dans l’application : <code>{{ decrypt($personne->two_factor_secret) }}</code></p>
        <form method="POST" action="{{ route('two-factor.confirm') }}">
            @csrf
            <label for="code">Code à 6 chiffres</label>
            <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required>
            <x-erreur champ="code" sac="confirmTwoFactorAuthentication" />
            <button type="submit">Activer la double vérification</button>
        </form>
    @elseif ($actif)
        @if (session('status') !== 'two-factor-authentication-confirmed')<p>La double vérification est active.</p>@endif
        <h3>Appareil de secours</h3>
        <p>Pour changer d’appareil, reconnectez-vous avec celui que vous gardez puis confirmez votre mot de passe dans les dix minutes.</p>
        @if ($personne->backup_two_factor_secret)
            <form method="POST" action="{{ route('appareil.perte') }}">@csrf
                <button>Conserver cet appareil et retirer l’autre</button>
            </form>
        @elseif (session('appareil.id') === $personne->id && session('appareil.expiration') > now()->timestamp)
            <p>Saisissez cette clé sur le deuxième appareil dans les cinq minutes.</p>
            <code>{{ decrypt(session('appareil.cle')) }}</code>
            <form method="POST" action="{{ route('appareil.confirmer') }}">@csrf
                <label for="confirmation">Code à six chiffres du deuxième appareil</label>
                <input type="text" name="code" id="confirmation" inputmode="numeric" autocomplete="one-time-code" required>
                <x-erreur champ="code"/>
                <button>Confirmer cet appareil</button>
            </form>
        @else
            <form method="POST" action="{{ route('appareil.preparer') }}">@csrf
                <button>Ajouter un appareil de secours</button>
            </form>
        @endif
    @else
        <p>La double vérification n’est pas active.</p>
        <form method="POST" action="{{ route('two-factor.enable') }}">
            @csrf
            <button type="submit">Activer la double vérification</button>
        </form>
    @endif

    @if ($montrerCodes)
        <p>Codes de secours : gardez-les en lieu sûr, chacun ne sert qu’une fois.</p>
        <ul>
            @foreach ($personne->recoveryCodes() as $codeDeSecours)
                <li><code>{{ $codeDeSecours }}</code></li>
            @endforeach
        </ul>
    @endif

    @if ($actif)
        <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
            @csrf
            <button type="submit">Générer de nouveaux codes de secours</button>
        </form>
    @endif

    @if ($personne->two_factor_secret)
        <form method="POST" action="{{ route('two-factor.disable') }}">
            @csrf
            @method('DELETE')
            <button type="submit">{{ $actif ? 'Désactiver la double vérification' : 'Annuler l’activation' }}</button>
        </form>
    @endif

    <h2>Fermer mon compte</h2>
    <p><a class="lien-compte" href="{{ route('mon-compte.fermer') }}">Lire ce qui s’arrête, puis décider</a></p>
</x-mise-en-page>
