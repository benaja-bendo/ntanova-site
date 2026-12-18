@extends('page')
@section('titre', $fiche->nom.' · '.$fiche->etiquette)
@section('contenu')
    <a class="retour" href="/ecoles/">← Les écoles</a>
    <article data-horaires-servis="{{ implode(' ', $fiche->horaires) }}">
        <h1>{{ $fiche->nom }}</h1>
        <p><strong>{{ $fiche->etiquette }}</strong></p>
        <p>{{ $fiche->arrondissement }} · {{ $fiche->ville }}</p>
        <dl>
            <dt>Niveaux</dt>
            <dd>{{ implode(' · ', $niveaux) }}</dd>
            <dt>Horaires</dt>
            <dd>{{ $horaires ?: 'Non renseignés' }}</dd>
        </dl>
    </article>
@endsection
