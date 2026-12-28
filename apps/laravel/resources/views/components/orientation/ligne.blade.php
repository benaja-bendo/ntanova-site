@props(['href', 'titre', 'detail' => null, 'icone' => null])
<a {{ $attributes->class('or-ligne') }} href="{{ $href }}">
    @if($icone)<x-public.icone :nom="$icone"/>@endif
    <span><strong>{{ $titre }}</strong>@if($detail)<small>{{ $detail }}</small>@endif</span>
    <x-public.icone nom="chevron"/>
</a>
