<x-public.page titre="Villes et quartiers du Congo-Brazzaville" rubrique="ecoles"
    description="Parcourez les pages d’écoles par ville, arrondissement et quartier en République du Congo. Retrouvez les écoles et formations déjà présentes dans l’annuaire."
    :assets="['resources/css/accueil.css']">
    <div class="cadre repertoire">
        <nav class="chemin" aria-label="Fil d’Ariane"><a href="/">Accueil</a><a href="/ecoles/">Écoles et formations</a></nav>
        <h1>Villes et quartiers</h1>
        <p>Choisissez une ville ou un secteur. L’annuaire s’enrichit au fil des contributions.</p>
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
                <p>Il n’y a pas encore de page avec une ville dans l’annuaire.</p>
            @endforelse
        </div>
        <p>Votre localité manque ? <a href="/contribuer/?type=manque">Signalez un établissement à NTanova.</a></p>
    </div>
</x-public.page>
