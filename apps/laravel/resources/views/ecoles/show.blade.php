@use('App\Metier\Annuaire\Horaire')
<x-layouts.public feuille="essai-annuaire" :titre="$fiche->nom.' · '.$fiche->etiquette.' · NTanova'" :description="$fiche->nom.', '.$fiche->etiquette.', '.$fiche->ville.'.'">
<div class="cadre annuaire-essai">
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
</div>
</x-layouts.public>
