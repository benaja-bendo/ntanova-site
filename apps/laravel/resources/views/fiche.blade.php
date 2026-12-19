<x-mise-en-page :titre="$nom" :public="true">
    @if ($libelle)<p>{{ $libelle }}</p>@endif
    <article>
        <h2>Horaires des cours</h2>
        <p data-horaires-servis="{{ $horaires }}" data-version="{{ $version }}" data-numero="{{ $numero }}">{{ $texte }}</p>
    </article>
    <p>École nº {{ $numero }}</p>
    <p><a href="{{ route('representation.index', ['numero'=>$numero]) }}">Je représente cette école</a></p>
    <p><a href="{{ route('annuaire') }}/">Toutes les écoles</a></p>
</x-mise-en-page>
