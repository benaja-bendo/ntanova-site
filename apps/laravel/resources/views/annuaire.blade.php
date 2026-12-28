@php
    $carte = $criteres->carte();
    $gps = $criteres->valeur('rayon') || $criteres->valeur('tri')==='proches';
    $assets = ['resources/css/recherche.css','resources/css/annuaire.css','resources/js/recherche.js'];
    // Là où la page peut classer les écoles par distance, sur l’appareil du lecteur.
    $proximite = ($carte || $gps) && $sites->total();
    if ($carte || $gps) $assets[]='resources/js/carte.js';
@endphp
<x-public.page vitrine :titre="$titre" :description="$description" rubrique="ecoles" :canonique="$canonique" :indexable="$indexable" :assets="$assets">
    @include('annuaire.recherche')
    <div @class(['cadre', 'annuaire', 'en-carte' => $carte && $sites->total()]) data-origine="{{ $criteres->lien(['page'=>$sites->currentPage()>1?$sites->currentPage():null]) }}">
        @include('annuaire.barre')
        <div class="an-colonnes">
            @include('annuaire.filtres')
            <div class="an-resultats">
                <div class="an-compte">
                    <h2 tabindex="-1" id="resultats">{{ $sites->total() }} {{ $sites->total()>1 ? 'résultats' : 'résultat' }}</h2>
                    @if($sites->hasPages())
                        <p class="an-page">
                            @if($sites->onFirstPage())<span aria-hidden="true"><x-public.icone nom="retour"/></span>@else<a href="{{ $sites->previousPageUrl() }}" aria-label="Page précédente"><x-public.icone nom="retour"/></a>@endif
                            <span>Page {{ $sites->currentPage() }} sur {{ $sites->lastPage() }}</span>
                            @if($sites->hasMorePages())<a href="{{ $sites->nextPageUrl() }}" aria-label="Page suivante"><x-public.icone nom="fleche"/></a>@else<span aria-hidden="true"><x-public.icone nom="fleche"/></span>@endif
                        </p>
                    @endif
                </div>
                @include('annuaire.actifs')
                @if($lus !== $criteres)
                    <p class="alerte actions" data-correction><span>Résultats pour <strong>{{ $lus->intitule() }}</strong></span> <a class="lien-icone" href="{{ $criteres->affiner(['exact'=>1]) }}">Chercher exactement « {{ $criteres->intitule() }} »</a></p>
                @endif
                @if($criteres->valeur('cadre'))
                    <p class="note">Dans une zone de la carte, seules les fiches avec un point sont retenues.</p>
                @endif
                @if($gps || $proximite)
                    <p class="alerte" data-attente-gps @if(!$gps) hidden @endif>Tous les résultats sont affichés, sans calcul de distance : NTanova ne garde pas votre position d’une page à l’autre. Touchez «&nbsp;Utiliser ma position&nbsp;».</p>
                @endif
                @if($criteres->texte->debut)
                    <p class="alerte">Seuls les groupes dont chaque séance commence {{ $criteres->texte->strict?'après':'à partir de' }} {{ str_replace(':',' h ',$criteres->texte->debut) }} sont retenus. Demandez si une place est disponible.
                        <a class="lien-icone" href="{{ $criteres->affiner(['q'=>implode(' ',$criteres->texte->termes)]) }}">Voir aussi tous les cours de cette recherche (sans limite d’heure)</a></p>
                @endif
                @if($criteres->valeur('frais'))<p class="note">Le filtre compare le montant mensuel le plus bas indiqué pour chaque site. Consultez la classe, l’année et les frais annexes sur sa page.</p>@endif
                @if($proximite)
                    @include('annuaire.carte')
                @endif
                <div class="lignes-ecoles" data-liste>
                    @forelse($sites as $site)
                        @include('annuaire.resultat', ['criteres'=>$lus, 'origine'=>$criteres])
                    @empty
                        @include('annuaire.vide')
                    @endforelse
                </div>
                {{ $sites->links('annuaire.pagination') }}
                @if($autres->isNotEmpty())
                    <section data-autres-resultats>
                        <h2>Autres résultats</h2>
                        <p>Ces formations bilingues mentionnent la langue recherchée. Vérifiez le contenu du cursus.</p>
                        <div class="lignes-ecoles">
                            @foreach($autres as $site)@include('annuaire.resultat', ['criteres'=>$lus, 'origine'=>null])@endforeach
                        </div>
                    </section>
                @endif
                @if($sites->total() > 3)
                    <p class="an-haut">
                        <a class="lien-icone" href="#contenu"><x-public.icone nom="haut"/>Haut</a>
                        @if($carte)<a class="lien-icone" href="#carte"><x-public.icone nom="carte"/>Revoir la carte</a>@endif
                    </p>
                @endif
            </div>
        </div>
        <nav class="suite actions" aria-label="Autres démarches">
            <a href="/villes/">Villes et quartiers</a>
            <a href="/methode/">Comprendre les mentions</a>
            <a href="/contribuer/?type=manque&amp;depuis=ecoles">Signaler une école absente</a>
            @if(config('espaces.hotes'))<a href="{{ route('ecole.entree') }}">Accéder à mon école</a>@endif
        </nav>
    </div>
</x-public.page>
