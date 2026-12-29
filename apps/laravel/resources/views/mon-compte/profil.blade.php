@php
    $enAttente = $personne->two_factor_secret && ! $personne->two_factor_confirmed_at;
    $actif = $personne->two_factor_secret && $personne->two_factor_confirmed_at;
    $montrerCodes = $enAttente || in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);
    $secondAppareil = session('appareil.id') === $personne->id && session('appareil.expiration') > now()->timestamp;
    $ouvrirDouble = $montrerCodes || $secondAppareil || $errors->has('code') || $errors->getBag('confirmTwoFactorAuthentication')->isNotEmpty();
@endphp
<x-mise-en-page titre="Profil et sécurité">
    @include('mon-compte.reglages')
    <a class="co-fermer" href="{{ route('mon-compte.fermer') }}">
        <span><strong>Fermer mon compte</strong><span>Voir les conséquences avant de décider</span></span>
        <x-public.icone nom="chevron"/>
    </a>
</x-mise-en-page>
