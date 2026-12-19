@php
    $personne = auth()->user();
    $enAttente = $personne->two_factor_secret && ! $personne->two_factor_confirmed_at;
    $actif = $personne->two_factor_secret && $personne->two_factor_confirmed_at;
    $montrerCodes = $enAttente || in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);
@endphp
<x-mise-en-page titre="Mon compte">
    <p>
        {{ $personne->name }}<br>
        {{ $personne->email }}
    </p>

    <h2>Invitations reçues</h2>
    <x-erreur champ="invitation" />
    @forelse ($invitations as $invitation)
        @if ($loop->first)<ul>@endif
        <li>
            {{ $invitation->institution->name }}@if ($invitation->campus) · {{ $invitation->campus->displayName() }}@endif<br>
            Rôle : {{ $invitation->role->libelle() }}, jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}
            <form method="POST" action="{{ route('mon-compte.invitations.accepter', $invitation) }}">
                @csrf
                <button type="submit">Accepter</button>
            </form>
            <form method="POST" action="{{ route('mon-compte.invitations.refuser', $invitation) }}">
                @csrf
                <button type="submit">Refuser</button>
            </form>
        </li>
        @if ($loop->last)</ul>@endif
    @empty
        <p>Aucune invitation en attente.</p>
    @endforelse

    <h2>Double vérification</h2>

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
        <p>La double vérification est active.</p>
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

    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Se déconnecter</button>
    </form>
</x-mise-en-page>
