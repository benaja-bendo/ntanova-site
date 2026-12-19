<x-mise-en-page :titre="$nom" :public="true">
    @if ($libelle)<p>{{ $libelle }}</p>@endif
    <article>
        <h2>Horaires des cours</h2>
        <p data-horaires-servis="{{ $horaires }}" data-version="{{ $version }}" data-numero="{{ $numero }}">{{ $texte }}</p>
    </article>
    @foreach ($rubriques as $section=>$rubrique)
        <article>
            <h2>{{ \App\Enums\RubriquePublique::from($section)->titre() }}</h2>
            <section data-rubrique="{{ $section }}" data-numero="{{ $numero }}" data-edition="{{ $rubrique['edition'] }}">
                @foreach ($rubrique['lignes'] as $ligne)
                    <p>{{ $ligne }}</p>
                @endforeach
            </section>
        </article>
    @endforeach
    @if ($confirmation)<p>Fiche confirmée par la direction le {{ $confirmation }}.</p>@endif
    <p>École nº {{ $numero }}</p>
    <p><a href="{{ route('representation.index', ['numero'=>$numero]) }}">Je représente cette école</a></p>
    <p><a href="{{ route('annuaire') }}/">Toutes les écoles</a></p>
</x-mise-en-page>
