@extends('page')
@section('titre', 'Les écoles')
@section('contenu')
    <h1>Les écoles</h1>
    <p>Ces deux fiches fictives montrent les sites d’une même école à Pointe-Noire.</p>
    <ul class="liste">
        @foreach ($fiches as $fiche)
            <li>
                <a href="{{ $fiche->chemin() }}">
                    <span>
                        {{ $fiche->nom }}
                        <strong>{{ $fiche->etiquette }}</strong>
                    </span>
                    <span aria-hidden="true">→</span>
                </a>
            </li>
        @endforeach
    </ul>
@endsection
