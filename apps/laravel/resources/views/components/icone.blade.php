{{-- Une icône du site (Icone.astro) : décorative, le texte à côté dit la même chose. --}}
@props(['nom', 'petite' => true])
<svg class="{{ $petite ? 'ico ico-s' : 'ico' }}" viewBox="0 0 24 24" aria-hidden="true" focusable="false">@foreach (\App\View\Icones::traces($nom) as $trace)<path d="{{ $trace }}"></path>@endforeach</svg>