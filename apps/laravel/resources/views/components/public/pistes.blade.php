@props(['pistes'])
{{-- Les quatre portes dessinées, communes à l’accueil et à « S’orienter » : pistes.js anime leurs pièces. --}}
<div class="pistes">
    @foreach($pistes as [$dessin, $titre, $detail, $lien])
        <a href="{{ $lien }}" class="piste-{{ $dessin }}">
            @include('accueil.pistes.'.$dessin)
            <x-public.icone nom="chevron"/>
            <strong>{{ $titre }}</strong>
            <small>{{ $detail }}</small>
        </a>
    @endforeach
</div>
