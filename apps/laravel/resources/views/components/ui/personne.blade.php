@props(['compte'])
{{-- L’initiale est un repère visuel : le nom ou le lien qui suit dit déjà qui. --}}
@php($personne = \App\Support\PersonneConnectee::de($compte))
<span {{ $attributes->class(['rond-personne']) }} aria-hidden="true">{{ $personne->initiale() }}</span>
