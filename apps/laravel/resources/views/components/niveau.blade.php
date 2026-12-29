@props(['niveau', 'compact' => false, 'precision' => null])
@use('App\Enums\NiveauPage')
@php($signe = match ($niveau) {
    NiveauPage::Tenue => 'papillon',
    NiveauPage::Verifiee => 'livre',
    default => null,
})
@if($compact && $signe)
    <button type="button" class="signe-page" popovertarget="mention-{{ $niveau->value }}" data-precision="{{ $precision }}">
        <img src="/build/assets/{{ $signe }}.svg" width="26" height="20" alt="">
        <span class="niveau niveau-{{ $niveau->value }} hors-ecran">{{ $niveau->libelle() }}</span>
    </button>
@elseif($compact)
    <span class="hors-ecran">{{ $niveau->libelle() }}</span>
@else
    <span {{ $attributes->class(['niveau', 'niveau-'.$niveau->value]) }}>
        @if($signe)<img src="/build/assets/{{ $signe }}.svg" width="26" height="20" alt="">@else<x-public.icone :nom="$niveau->icone()"/>@endif{{ $niveau->libelle() }}</span>
@endif
