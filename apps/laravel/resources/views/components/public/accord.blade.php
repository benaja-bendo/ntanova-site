@props(['rubrique','section','numero'])
{{-- Le constat de publication lit exactement les mêmes lignes que la famille. --}}
<section data-rubrique="{{ $section }}" data-numero="{{ $numero }}" data-edition="{{ $rubrique['edition'] }}">
    @foreach ($rubrique['lignes'] as $ligne)
        <p>{{ $ligne }}</p>
    @endforeach
</section>
