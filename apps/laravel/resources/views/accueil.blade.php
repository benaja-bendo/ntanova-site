<x-public.page accueil titre="Trouvez une école ou une formation au Congo-Brazzaville"
    description="Cherchez par niveau, cours, ville ou quartier en République du Congo. Repérez l’entrée, consultez les frais publiés et préparez vos questions avant une visite."
    :donnees="$donnees" :assets="['resources/css/recherche.css', 'resources/css/accueil.css', 'resources/js/recherche.js', 'resources/js/accueil.js']">
    <section class="accueil-intro">
        <div class="cadre ouverture">
            <div class="titre-accueil">
                <span class="pays-accueil">Congo-Brazzaville</span>
                <h1>Trouvez une école<br> ou une <em>formation.</em></h1>
            </div>
            {{-- Ces fichiers restent un an dans le cache des navigateurs : un dessin retouché prend un nouveau nom. --}}
            <picture>
                <source type="image/webp" srcset="/build/assets/livre-transparent-480.webp 480w, /build/assets/livre-transparent-850.webp 850w"
                    sizes="(max-width:740px) 48vw, (max-width:1220px) 42vw, 555px">
                <img width="1080" height="720" alt="" fetchpriority="high" src="/build/assets/livre-transparent-850.webp">
            </picture>
            <p>Pas de nom d’école en tête&nbsp;? Un quartier ou un niveau suffit pour commencer.</p>
            <form role="search" method="get" action="/ecoles/" data-recherche>
                <x-public.champs>
                    @foreach(array_slice($suggestions, 0, 40) as $lieu)<option value="{{ $lieu }}"></option>@endforeach
                </x-public.champs>
                <div class="raccourcis">
                    <a href="/ecoles/?rythme=soir"><x-public.icone nom="soir"/>Cours du soir</a>
                    <button type="submit" name="tri" value="proches"><x-public.icone nom="position"/>Près de moi</button>
                    <button type="submit" name="vue" value="carte"><x-public.icone nom="carte"/>Voir la carte</button>
                </div>
            </form>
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
                            @php($critereLieu = array_key_first($ville['criteres']) ?? 'ville')
                            <a href="{{ $ville['lien'] }}" data-lieu="{{ $ville['chemin'] }}" data-ville="{{ $ville['nom'] }}" data-cle="{{ $ville['cle'] }}" data-critere="{{ $critereLieu }}" @if($loop->index >= 8) hidden @endif><strong>{{ $ville['nom'] }}</strong>
                                <span data-nombre>{{ number_format($ville['total'], 0, ',', "\u{A0}") }} {{ $ville['total'] > 1 ? 'sites' : 'site' }}@if($ville['situes'] > 0 && $ville['situes'] < $ville['total']) · {{ $ville['situes'] }} sur carte @endif</span>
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
        <h2>Une école manque ?</h2>
        <p>Indiquez son nom, sa ville et un repère.</p>
        <a class="bouton" href="/contribuer/?type=manque&amp;depuis=accueil">Signaler une école <x-public.icone nom="fleche"/></a>
    </section>
    <section class="sources-accueil">
        <div class="cadre">
            <div>
                <h2>Qui tient la page ?</h2>
                <a class="lien-icone" href="/methode/#mentions">Voir notre méthode <x-public.icone nom="fleche"/></a>
            </div>
            <div>
                <h3><img src="/build/assets/livre.svg" alt="" width="31" height="24" loading="lazy">Vérifiée avec l’école</h3>
                <p>L’école a confirmé les informations.</p>
            </div>
            <div>
                <h3><img src="/build/assets/papillon.svg" alt="" width="31" height="24" loading="lazy">Tenue par l’école</h3>
                <p>Son équipe peut aussi les mettre à jour.</p>
            </div>
        </div>
    </section>
    <section class="cadre demarche direction">
        <img width="246" height="172" src="/build/assets/direction.svg" alt="" loading="lazy">
        <h2>Vous représentez une école ?</h2>
        <p>Vérifiez votre page et proposez vos corrections.</p>
        <a class="bouton secondaire" href="/pour-les-ecoles/">Retrouver ma fiche <x-public.icone nom="fleche"/></a>
    </section>
</x-public.page>
