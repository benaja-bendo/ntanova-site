@use('App\Metier\Annuaire\Horaire')
<x-layouts.public :titre="$fiche->nom.' · '.$fiche->etiquette">
    <a class="retour" href="{{ route('ecoles.index', absolute: false) }}">← Les écoles</a>
    <article data-horaires-servis="{{ implode(' ', array_column($fiche->horaires, 'value')) }}">
        <h1>{{ $fiche->nom }}</h1>
        <p><strong>{{ $fiche->etiquette }}</strong></p>
        <p>{{ $fiche->arrondissement }} · {{ $fiche->ville }}</p>
        <dl>
            <dt>Niveaux</dt>
            <dd>{{ implode(' · ', array_map(fn ($niveau) => $niveau->libelle(), $fiche->niveaux)) }}</dd>
            <dt>Horaires</dt>
            <dd>{{ implode(' · ', Horaire::libelles($fiche->horaires)) ?: 'Non renseignés' }}</dd>
        </dl>
    </article>
</x-layouts.public>
