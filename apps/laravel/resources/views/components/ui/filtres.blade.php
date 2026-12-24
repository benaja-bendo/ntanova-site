@props(['choix', 'nombres', 'actif' => null, 'nom' => 'Filtrer la liste'])
{{-- Des filtres qui sont des liens : ils marchent sans script. Chaque nombre vient du même calcul que la liste. --}}
<nav {{ $attributes->class(['filtres']) }} aria-label="{{ $nom }}">
    @foreach (['tout' => 'Tout'] + $choix as $cle => $libelle)
        <a href="{{ route('admin', $cle === 'tout' ? [] : ['filtre' => $cle]) }}" data-filtre="{{ $cle }}" data-nombre="{{ $nombres[$cle] }}" @if ($cle === ($actif ?? 'tout')) aria-current="true" @endif>{{ $libelle }} <span aria-hidden="true">·</span> {{ $nombres[$cle] }}</a>
    @endforeach
</nav>
