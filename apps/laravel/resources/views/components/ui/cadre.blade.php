@props(['cadre'])
{{-- Colonne sur ordinateur, barre du bas au téléphone : un seul menu, donc un seul repère de page. --}}
<div class="cote">
    <a class="marque" href="{{ route('accueil') }}" aria-label="NTanova, accueil du site"><x-public.marque/>NTanova</a>
    <nav class="menu-local" aria-label="{{ $cadre->nom }}">
        @foreach ($cadre->groupes as $titre => $entrees)
            <h2>{{ $titre }}</h2>
            <ul>
                @foreach ($entrees as $entree)
                    <li @class([$entree->largeur => $entree->largeur])>
                        <a href="{{ $entree->url }}" @if ($entree->courant) aria-current="{{ $entree->courant }}" @endif><x-public.icone :nom="$entree->icone"/><span>{{ $entree->libelle }}</span></a>
                    </li>
                @endforeach
            </ul>
        @endforeach
    </nav>
    <div class="dehors">
        <a href="{{ route('accueil') }}">Voir le site</a>
        <x-ui.sortie/>
    </div>
</div>
<header class="haut">
    @if ($cadre->espace === 'compte')
        <a class="etroit" href="{{ route('accueil') }}">Voir le site</a>
    @else
        <a href="{{ route('mon-compte') }}"><x-public.icone nom="compte"/>Mon compte</a>
    @endif
</header>
<div class="droite">{{ $slot }}</div>
