@props(['ton' => 'attente'])
{{-- Une pastille : le mot dit l'état, le signe et la couleur ne font que l'appuyer. Tons : publie, attente, incomplet, urgent. --}}
@php($signe = ['publie' => 'coche', 'attente' => 'horloge'][str_replace('pastille-', '', $ton)] ?? null)
<span {{ $attributes->class(['pastille-etat', str_starts_with($ton, 'pastille-') ? $ton : 'pastille-'.$ton]) }}>@if ($signe)<x-public.icone :nom="$signe"/>@endif{{ $slot }}</span>
