@props(['nom', 'detail' => null, 'icone' => null])
{{-- Une page où aller : son nom, puis ce qu'on y trouve. --}}
<a {{ $attributes->class(['place']) }}>
    @if ($icone)<span class="place-icone"><x-public.icone :nom="$icone"/></span>@endif
    <span><strong>{{ $nom }}</strong>@if ($detail)<span>{{ $detail }}</span>@endif</span>
</a>
