<x-public.page titre="Trouvez une école ou une formation au Congo-Brazzaville"
    description="Cherchez par niveau, cours, ville ou quartier en République du Congo. Repérez l’entrée, consultez les frais publiés et préparez vos questions avant une visite."
    :donnees="$donnees" :assets="['resources/css/annuaire.css','resources/css/accueil.css','resources/js/recherche.js']">
    <section class="accueil-intro">
        <div class="cadre ouverture">
            <div class="promesse">
                <h1>Trouvez une école ou une formation au <em>Congo-Brazzaville.</em></h1>
                <p>Repérez le lieu et préparez vos questions avant de vous déplacer.</p>
                <form role="search" method="get" action="/ecoles/" data-recherche>
                    <x-public.champs accueil>
                        @foreach(array_slice($suggestions,0,40) as $lieu)<option value="{{ $lieu }}"></option>@endforeach
                    </x-public.champs>
                </form>
                <nav aria-label="Exemples de recherche" class="idees">
                    <span>Par exemple</span>
                    <a href="/ecoles/?niveau=P">Primaire</a>
                    <a href="/ecoles/?q=anglais%20soir">Anglais le soir</a>
                    <a href="/ecoles/?diplome=licence">Licence</a>
                </nav>
            </div>
            @include('accueil.dessin')
        </div>
    </section>
    <div class="cadre suite-accueil">
        @if($villes)
            <section aria-labelledby="titre-villes" class="villes-accueil">
                <div class="actions">
                    <h2 id="titre-villes">Chercher par ville</h2>
                    <a class="lien-icone" href="/villes/">Villes et quartiers <x-public.icone nom="fleche"/></a>
                </div>
                <div class="villes-dessinees">
                    @foreach(array_slice($villes,0,3) as $ville)
                        @include('accueil.ville')
                    @endforeach
                </div>
            </section>
        @endif
        <section class="autres-entrees" aria-label="Trouver son chemin">
            <article>
                <img width="220" height="196" alt="" src="/dessins/orienter-carrefour.svg" loading="lazy">
                <div>
                    <h2>Vous hésitez encore ?</h2>
                    <p>Partez de ce que vous aimez faire ou de votre parcours scolaire pour explorer des métiers et des études.</p>
                    <a class="lien-icone" href="/orienter/">S’orienter <x-public.icone nom="fleche"/></a>
                </div>
            </article>
            <article>
                <img width="220" height="196" alt="" src="/dessins/ecole-directrice.svg" loading="lazy">
                <div>
                    <h2>Vous dirigez un établissement ?</h2>
                    <p>Retrouvez votre page, corrigez une information ou présentez les formations de votre établissement.</p>
                    <a class="lien-icone" href="/pour-les-ecoles/">Pour les écoles <x-public.icone nom="fleche"/></a>
                </div>
            </article>
        </section>
        <aside class="actions completer">
            <p>Une école manque dans l’annuaire ?</p>
            <a class="lien-icone" href="/contribuer/?type=manque">La signaler à NTanova <x-public.icone nom="fleche"/></a>
        </aside>
    </div>
</x-public.page>
