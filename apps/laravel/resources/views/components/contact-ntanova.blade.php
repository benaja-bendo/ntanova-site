{{--
    Qui répond, et comment lui écrire (ContactNtanova.astro) : le responsable et l'adresse viennent de la configuration, jamais du
    code. Sans l'un d'eux, aucune ligne vide. Le bouton mène au formulaire de la page quand on en donne un (Contact y mène
    toujours), sinon à WhatsApp, ou n'existe pas.
--}}
@inject('portes', 'App\Routing\PortesVersNtanova')
@props(['message' => 'Bonjour NTanova, ', 'bouton' => true, 'formulaire' => null])
@php
    $responsable = config()->string('ntanova.responsable');
    $courriel = config()->string('ntanova.contact_email');
    $whatsapp = $portes->whatsApp($message);
    $versFormulaire = $formulaire ? $portes->arrivee($formulaire['vers'], $formulaire['depuis']) : null;
    $entree = $versFormulaire ?? $whatsapp;
@endphp
@if ($responsable !== '' || $courriel !== '')
    <p class="contact-ntanova">@if ($responsable !== '')<b>Responsable&nbsp;:</b> {{ $responsable }}@endif{{ $responsable !== '' && $courriel !== '' ? ' · ' : '' }}@if ($courriel !== '')<b>Contact&nbsp;:</b> <a href="mailto:{{ $courriel }}">{{ $courriel }}</a>@endif</p>
@endif
@if ($bouton && $entree)
    <a class="bouton contact-whatsapp" href="{{ $entree }}">{{ $versFormulaire ? $formulaire['texte'] : 'Écrire à NTanova sur WhatsApp' }}</a>
@endif
