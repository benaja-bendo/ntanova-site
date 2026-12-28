<x-public.page vitrine titre="Villes et quartiers du Congo-Brazzaville" rubrique="ecoles"
    description="Parcourez les fiches d’écoles par ville, arrondissement et quartier en République du Congo. Retrouvez les écoles et formations déjà présentes dans l’annuaire."
    :assets="['resources/css/annuaire.css', 'resources/css/accueil.css']">
    <div class="an-tete">
        <div class="cadre">
            <nav class="chemin" aria-label="Fil d’Ariane"><a href="/">Accueil</a><a href="/ecoles/">Écoles et formations</a></nav>
            <h1>Villes et quartiers</h1>
        </div>
    </div>
    <div class="cadre repertoire">
        <p>Les compteurs ne disent que ce qui est déjà dans l’annuaire, pas le nombre d’écoles d’un lieu.</p>
        <div class="villes-dessinees">
            @forelse($villes as $ville)
                <section>
                    @include('accueil.ville')
                    <ul>
                        @foreach($lieux as $lieu)
                            @if(array_key_last($lieu['parents'])===$ville['chemin'] && $lieu['total'])
                                <li><a href="{{ $lieu['lien'] }}">{{ $lieu['nom'] }} <span>{{ $lieu['total'] }}</span></a></li>
                            @endif
                        @endforeach
                    </ul>
                </section>
            @empty
                <p>Il n’y a pas encore de fiche avec une ville dans l’annuaire.</p>
            @endforelse
        </div>
        @if($sansVille > 0)
            <p>{{ $sansVille === 1 ? '1 fiche n’indique pas encore sa ville' : $sansVille.' fiches n’indiquent pas encore leur ville' }}. <a href="/ecoles/">Voir tout l’annuaire</a></p>
        @endif
        <p>Votre localité manque&nbsp;? <a href="/contribuer/?type=manque&amp;depuis=villes">Signalez un établissement à NTanova.</a></p>
    </div>
</x-public.page>
