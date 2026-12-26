@props(['nom', 'libelle', 'id' => null, 'aide' => null, 'lignes' => null, 'fautif' => true, 'erreur' => null])
{{-- Un champ, son nom au-dessus, son aide, et sa faute juste dessous. « fautif » : faux quand la faute vient d'un autre formulaire de la page. « erreur » impose la phrase. --}}
@php
    $id ??= $nom;
    $faute = $erreur ?? ($fautif && $errors->has($nom) ? $errors->first($nom) : null);
    $liens = trim(($aide ? "aide-{$id} " : '').($faute ? "faute-{$id}" : ''));
    $champ = $attributes->merge(['id' => $id, 'name' => $nom] + ($liens ? ['aria-describedby' => $liens] : []) + ($faute ? ['aria-invalid' => 'true', 'autofocus' => true] : []));
@endphp
<label for="{{ $id }}">{{ $libelle }}</label>
@if ($aide)<p class="indication" id="aide-{{ $id }}">{{ $aide }}</p>@endif
@if ($lignes)
    <textarea rows="{{ $lignes }}" {{ $champ }}>{{ $slot }}</textarea>
@else
    <input {{ $champ->merge(['type' => 'text']) }}>
@endif
@if ($faute)<p class="erreur" role="alert" id="faute-{{ $id }}">{{ $faute }}</p>@endif
