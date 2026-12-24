@props(['titre' => null])
{{-- Un cadre blanc autour d'un seul sujet. --}}
<section {{ $attributes->class(['dossier']) }}>
    @if ($titre)<h2>{{ $titre }}</h2>@endif
    {{ $slot }}
</section>
