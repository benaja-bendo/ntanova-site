@props(['cadre'])
{{-- Colonne sur ordinateur, barre du bas au téléphone : un seul menu, donc un seul repère de page. --}}
{{-- « Mon compte » garde l’en-tête du site ; une école et l’administration ont leur propre colonne. --}}
@php($personnel = $cadre->espace === 'compte')
<div class="cote">
    @if ($personnel)
        <div class="cote-suit">
        <p class="cote-personne"><x-ui.personne :compte="auth()->user()"/><strong>{{ auth()->user()->name }}</strong></p>
    @else
        <a class="marque" href="{{ route('accueil') }}" aria-label="NTanova, accueil du site"><x-public.marque/><span>NTanova<small>{{ $cadre->espace === 'ecole' ? 'Espace écoles' : $cadre->nom }}</small></span></a>
    @endif
    <nav class="menu-local" aria-label="{{ $cadre->nom }}">
        @foreach ($cadre->groupes as $titre => $entrees)
            @unless ($personnel)<h2>{{ $titre }}</h2>@endunless
            <ul>
                @foreach ($entrees as $entree)
                    <li @class([$entree->largeur => $entree->largeur])>
                        <a href="{{ $entree->url }}" @if ($entree->courant) aria-current="{{ $entree->courant }}" @endif @if ($entree->nouveaux) aria-label="{{ $entree->libelle }}, {{ $entree->nouveaux }} non {{ $entree->nouveaux > 1 ? 'lus' : 'lu' }}" @endif><x-public.icone :nom="$entree->icone"/><span>{{ $entree->libelle }}</span>@if ($entree->nouveaux)<b class="menu-nouveaux" data-n="{{ $entree->nouveaux }}" aria-hidden="true"></b>@endif</a>
                    </li>
                @endforeach
            </ul>
        @endforeach
    </nav>
    <div class="dehors">
        @unless ($personnel)<a href="{{ route('accueil') }}">Voir le site</a>@endunless
        <x-ui.sortie/>
    </div>
    @if ($personnel)
        </div>
    @endif
</div>
@unless ($personnel)
    {{-- L'écran « Écoles » a son propre champ, qui garde aussi le filtre : jamais deux champs pareils. --}}
    @php($recherche = request()->routeIs('admin.catalogue.index', 'admin.invitations.index') ? null : collect($cadre->groupes)->flatten(1)->firstWhere('cle', 'ecoles'))
    <header @class(['haut', 'haut-recherche' => $cadre->espace === 'admin' && $recherche])>
        {{-- La recherche ouvre le catalogue : seulement pour qui a l'entrée « Écoles ». --}}
        @if ($cadre->espace === 'admin' && $recherche)
            <form method="get" action="{{ $recherche->url }}" role="search" class="chercher-ecole">
                <x-public.icone nom="recherche"/>
                <input type="search" name="recherche" maxlength="120" aria-label="Chercher une école" placeholder="Chercher une école" enterkeyhint="search">
            </form>
        @endif
        <a href="{{ route('mon-compte') }}"><x-ui.personne :compte="auth()->user()"/>Mon compte</a>
    </header>
@endunless
<div class="droite">{{ $slot }}</div>
