@props(['niveau'])
{{-- La seule pastille d'une page. Les mots suffisent ; la couleur et le dessin aident, sans jamais dire seuls. --}}
<span {{ $attributes->class(['niveau', 'niveau-'.$niveau->value]) }}><x-public.icone :nom="$niveau->icone()"/>{{ $niveau->libelle() }}</span>
