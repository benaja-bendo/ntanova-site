<x-public.page vitrine :titre="$titre" rubrique="ecoles" :description="$description" :canonique="$canonique"
    :indexable="$sites->total()>0" :donnees="$donnees" :assets="['resources/css/annuaire.css','resources/js/recherche.js']">
    <div class="an-tete">
        <div class="cadre">
            <nav class="chemin" aria-label="Fil d’Ariane">
                <a href="/villes/">Villes et quartiers</a>
                @foreach($lieu['parents'] as $chemin=>$nom)<a href="/ecoles/{{ $chemin }}/">{{ $nom }}</a>@endforeach
            </nav>
            <h1>{{ $titre }}</h1>
        </div>
    </div>
    <div class="cadre annuaire lieu">
        @if($secteurs)
            <nav class="criteres-actifs" aria-label="Préciser le lieu">
                @foreach($secteurs as $secteur)
                    <a href="{{ $secteur['lien'] }}">{{ $secteur['nom'] }} ({{ $secteur['total'] }})</a>
                @endforeach
            </nav>
        @endif
        @if($sites->total())
            <div class="an-compte">
                <h2 id="resultats">{{ $sites->total() }} {{ $sites->total()>1 ? 'fiches' : 'fiche' }}</h2>
                @include('annuaire.legende')
                <a class="lien-icone" href="{{ $criteres->lien() }}"><x-public.icone nom="filtre"/>Filtrer</a>
                @if($lieu['situes'])<a class="bouton secondaire" href="{{ $criteres->lien(['vue'=>'carte']) }}"><x-public.icone nom="carte"/>Voir la carte</a>@endif
            </div>
            <div class="lignes-ecoles" data-origine="{{ url($lieu['lien']).'/'.($sites->currentPage()>1 ? '?page='.$sites->currentPage() : '') }}">
                @foreach($sites as $site)@include('annuaire.resultat', ['origine' => $criteres])@endforeach
            </div>
            {{ $sites->links('annuaire.pagination') }}
        @else
            <section class="aucun">
                <h2>Aucune fiche publiée ici pour le moment</h2>
                <p>Des établissements peuvent encore manquer dans l’annuaire.</p>
                <div class="actions">
                    @foreach(array_slice($villes,0,4) as $ville)<a class="lien-icone" href="{{ $ville['lien'] }}">{{ $ville['nom'] }}</a>@endforeach
                    <a class="lien-icone" href="/ecoles/">Voir tout l’annuaire</a>
                </div>
            </section>
        @endif
        <div class="suite actions">
            <a href="/methode/">D’où viennent ces informations ?</a>
            <a href="/contribuer/?type=manque&amp;depuis=villes">Signaler une école absente</a>
        </div>
    </div>
</x-public.page>
