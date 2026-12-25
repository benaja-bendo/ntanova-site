@props(['nom', 'valeurs'])
{{-- Une liste déjà saisie qui voyage avec le formulaire. --}}
@foreach ($valeurs as $rang => $ligne)
    @foreach ($ligne as $champ => $valeur)
        @if (is_scalar($valeur) && $valeur !== '')
            <input type="hidden" name="{{ $nom }}[{{ $rang }}][{{ $champ }}]" value="{{ $valeur }}">
        @endif
    @endforeach
@endforeach
