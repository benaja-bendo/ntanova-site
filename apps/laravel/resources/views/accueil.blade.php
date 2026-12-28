<x-public.page accueil titre="Trouvez une école ou une formation au Congo-Brazzaville"
    description="Cherchez par niveau, cours, ville ou quartier en République du Congo. Repérez l’entrée, consultez les frais publiés et préparez vos questions avant une visite."
    :donnees="$donnees" :assets="['resources/css/accueil.css', 'resources/js/recherche.js', 'resources/js/accueil.js']">
    <section class="accueil-intro">
        <div class="cadre ouverture">
            <h1>Trouvez une école<br> ou une <em>formation.</em></h1>
            <picture>
                <source type="image/webp" srcset="/build/assets/livre-480.webp 480w, /build/assets/livre-850.webp 850w"
                    sizes="(max-width:740px) 48vw, (max-width:1220px) 42vw, 555px">
                <img width="1080" height="720" alt="" fetchpriority="high" src="/build/assets/livre-850.webp">
            </picture>
            <p>Pour vous ou un proche, comparez les lieux d’études <span class="pays-accueil">au Congo-Brazzaville.</span></p>
            <form role="search" method="get" action="/ecoles/" data-recherche>
                <x-public.champs accueil>
                    @foreach(array_slice($suggestions, 0, 40) as $lieu)<option value="{{ $lieu }}"></option>@endforeach
                </x-public.champs>
                <div class="raccourcis">
                    <a href="/ecoles/?rythme=soir"><x-public.icone nom="soir"/>Cours du soir</a>
                    <button type="submit" name="tri" value="proches"><x-public.icone nom="position"/>Près de moi</button>
                    <button type="submit" name="vue" value="carte"><x-public.icone nom="carte"/>Voir la carte</button>
                </div>
            </form>
            {{-- Les pictogrammes que le script pose devant chaque suggestion, selon sa nature. --}}
            @foreach(['Niveau' => 'livre', 'Formation' => 'ecole', 'École' => 'batiment', 'Ville' => 'lieu', 'Arrondissement' => 'lieu', 'Quartier' => 'lieu', 'suite' => 'chevron'] as $nature => $picto)
                <template data-picto="{{ $nature }}"><x-public.icone :nom="$picto"/></template>
            @endforeach
        </div>
    </section>
    @include('accueil.choix')
    @if($villes)
        <section class="explorer" aria-labelledby="titre-villes">
            <div class="cadre territoire">
                <div>
                    <h2 id="titre-villes" tabindex="-1">Explorer par ville</h2>
                    {{-- Affiché quand les mots de la recherche réduisent les nombres. --}}
                    <p class="filtre-villes" hidden><span role="status"></span> <button type="button">Effacer le filtre</button></p>
                    {{-- Toutes les villes sont écrites : au repos les huit premières se voient, le filtre montre aussi les suivantes. --}}
                    <div class="lieux">
                        @foreach($villes as $ville)
                            <a href="{{ $ville['lien'] }}" data-lieu="{{ $ville['chemin'] }}" data-ville="{{ $ville['nom'] }}" data-cle="{{ $ville['cle'] }}" @if($loop->index >= 8) hidden @endif><strong>{{ $ville['nom'] }}</strong>
                                <span data-nombre>{{ $ville['total'] }} {{ $ville['total'] > 1 ? 'sites' : 'site' }}</span>
                                <x-public.icone nom="chevron"/>
                            </a>
                        @endforeach
                    </div>
                    <nav class="actions" aria-label="Explorer les lieux">
                        <a class="lien-icone" href="/villes/"><x-public.icone nom="liste"/>Voir les quartiers</a>
                        <a class="lien-icone" href="/ecoles/?vue=carte" data-carte><x-public.icone nom="carte"/>Ouvrir la carte</a>
                    </nav>
                </div>
                @include('accueil.dessin')
            </div>
        </section>
    @endif
    <section class="cadre demarche manque">
        <img width="220" height="148" src="/build/assets/signalement.svg" alt="" loading="lazy">
        <h2>Il manque une école dans l’annuaire ?</h2>
        <p>Indiquez son nom, sa ville et un repère pour nous aider à la retrouver.</p>
        <a class="bouton" href="/contribuer/?type=manque">Signaler une école <x-public.icone nom="fleche"/></a>
    </section>
    <section class="sources-accueil">
        <div class="cadre">
            <div>
                <h2>D’où viennent les informations ?</h2>
                <a class="lien-icone" href="/methode/">Voir notre méthode <x-public.icone nom="fleche"/></a>
            </div>
            <div>
                <h3><x-public.icone nom="lieu"/>Vue sur place</h3>
                <p>Un membre du réseau NTanova a vu l’école à cette adresse.</p>
            </div>
            <div>
                <h3><x-public.icone nom="batiment"/>Vérifiée avec l’école</h3>
                <p>L’établissement a relu et approuvé sa fiche.</p>
            </div>
        </div>
    </section>
    <section class="cadre demarche direction">
        <img width="246" height="172" src="/build/assets/direction.svg" alt="" loading="lazy">
        <h2>Vous représentez une école ?</h2>
        <p>Vérifiez les informations que les familles consultent et proposez vos corrections.</p>
        <a class="bouton secondaire" href="/pour-les-ecoles/">Retrouver ma fiche <x-public.icone nom="fleche"/></a>
    </section>
</x-public.page>
