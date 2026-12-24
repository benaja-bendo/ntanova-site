@props(['site', 'attend' => false])
@use('App\Actions\Pages\NiveauDePage')
@use('App\Enums\Publication')
{{--
    Ce que deviendra la pastille. Avec un compte d'école, en haut de l'écran ; sans compte, contre le bouton qui publie, une fois
    par école. Rien à dire quand la pastille ne repose pas sur le oui de l'école.
--}}
@php($niveau = $site->publication === Publication::Publiee ? app(NiveauDePage::class)->de($site) : null)
@if ($niveau?->oui)
    @if ($attend)
        <x-ui.message>Cette page est « {{ $niveau->niveau->libelle() }} ». Ta correction attend le oui de l’école : rien ne change avant, et la pastille reste.</x-ui.message>
    @else
        @once('avant-correction-'.$site->id)
        <x-ui.message>Cette page est « {{ $niveau->niveau->libelle() }} ». Si tu publies un ajout ou une correction, la pastille redescendra à « {{ $niveau->sansOui->libelle() }} », jusqu’au nouveau oui de l’école. <a href="{{ route('admin.catalogue.site', $site) }}#niveau">Noter son oui</a></x-ui.message>
        @endonce
    @endif
@endif
