@props(['choix', 'nombres' => null, 'actif' => null, 'nom' => 'Filtrer la liste', 'tout' => 'Tout', 'adresses' => null])
{{-- Des filtres qui sont des liens : ils marchent sans script. Chaque nombre vient du même calcul que la liste. « tout » vide : pas de premier choix. --}}
<nav {{ $attributes->class(['filtres']) }} aria-label="{{ $nom }}">
    @foreach (array_filter(['tout' => $tout]) + $choix as $cle => $libelle)
        <a href="{{ $adresses[$cle] ?? route('admin', $cle === 'tout' ? [] : ['filtre' => $cle]) }}" data-filtre="{{ $cle }}" @if ($nombres) data-nombre="{{ $nombres[$cle] }}" @endif @if ($cle === ($actif ?? 'tout')) aria-current="true" @endif>{{ $libelle }}@if ($nombres) <span aria-hidden="true">·</span> {{ $nombres[$cle] }}@endif</a>
    @endforeach
</nav>
