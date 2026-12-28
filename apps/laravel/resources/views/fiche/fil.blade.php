@use('App\Support\AdressesPubliques')
{{-- Le fil ne change jamais ; le retour vers la recherche a sa place à droite et paraît quand son origine est sûre. --}}
<div class="cadre fiche-fil">
    <nav class="chemin" aria-label="Fil d’Ariane">
        <a href="{{ $racine }}/ecoles/">Écoles</a>
        @if($site->city)<a href="{{ $racine }}/ecoles/{{ Str::slug($site->city) }}/">{{ $site->city }}</a>@endif
        @if($site->district && $site->district !== $site->city)<a class="secteur" href="{{ AdressesPubliques::annuaire(['ville' => $site->city, 'ou' => $site->district]) }}">{{ $site->district }}</a>@endif
    </nav>
    <a class="retour-recherche" href="{{ $racine }}/ecoles/" data-retour hidden><x-public.icone nom="retour"/><span>Retour</span> <span data-retour-vers></span></a>
</div>
