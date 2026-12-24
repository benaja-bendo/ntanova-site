@props(['ton' => 'attente'])
{{-- Une pastille : le mot dit l'état, la couleur ne fait que l'appuyer. Tons : publie, attente, incomplet, urgent. --}}
<span {{ $attributes->class(['pastille-etat', str_starts_with($ton, 'pastille-') ? $ton : 'pastille-'.$ton]) }}>{{ $slot }}</span>
