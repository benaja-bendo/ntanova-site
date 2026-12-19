<x-mise-en-page titre="Les écoles" :public="true">
    <section class="recherche" aria-label="Recherche dans l’annuaire">
        <div class="introduction">
            <div>
                <p class="surtitre">Annuaire · Congo-Brazzaville</p>
                <h1>Trouver une école</h1>
                <p>{{ config('espaces.simulation') ? 'Démonstration locale. Les écoles et les renseignements sont fictifs.' : 'Consultez les fiches et partagez-les avec vos proches, sans compte.' }}</p>
            </div>
            <div class="famille-accueil" aria-hidden="true"></div>
        </div>
        <form action="{{ route('annuaire') }}/" role="search" method="get">
            <label for="q">Nom, quartier ou numéro
                <input type="search" id="q" name="q" maxlength="100" placeholder="Par exemple, Pirogues" value="{{ $recherche }}">
            </label>
            <label for="ville">Ville
                <select id="ville" name="ville">
                    <option value="">Toutes les villes</option>
                    @foreach($villes as $choix)
                        <option value="{{ $choix }}" @selected($ville === $choix)>{{ $choix }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">Rechercher</button>
        </form>
    </section>
    <div class="resultats">
        <h2>{{ $sites->total() }} {{ $sites->total()>1 ? 'fiches' : 'fiche' }}</h2>
        @if($recherche !== '' || $ville !== '')<a class="lien-compte" href="{{ route('annuaire') }}/">Effacer les filtres</a>@endif
    </div>
    <div class="grille-annuaire">
        @forelse ($sites as $site)
            <article>
                <a class="ecole-publique" href="{{ $site->adressePublique() }}/">
                    <x-rond-ecole :ecole="$site->institution"/>
                    <div class="nom-public">
                        <div class="nom-et-exemple">
                            <h3>{{ $site->institution->name }}</h3>
                            @if(config('espaces.simulation'))<small>Exemple</small>@endif
                        </div>
                        <p>{{ implode(' · ', array_filter([$site->label, $site->district, $site->city])) }}</p>
                    </div>
                    <div class="bas-fiche">
                        <span>École nº {{ $site->public_number }}</span>
                        <span>Voir la page publique <span aria-hidden="true">→</span></span>
                    </div>
                </a>
            </article>
        @empty
            <p class="dossier">{{ $recherche !== '' || $ville !== '' ? 'Aucune fiche ne correspond à cette recherche. Essayez un autre nom ou retirez le filtre de ville.' : 'Il n’y a pas encore de fiche à consulter.' }}</p>
        @endforelse
    </div>
    {{ $sites->links() }}
    <nav class="suite" aria-label="Autres démarches">
        <a href="{{ route('signalements.index') }}">Signaler une école absente</a>
        @if(config('espaces.hotes'))<a href="{{ route('ecole.entree') }}">Accéder à mon école</a>@endif
    </nav>
</x-mise-en-page>
