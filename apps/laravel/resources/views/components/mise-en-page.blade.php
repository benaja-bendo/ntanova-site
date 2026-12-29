@props(['titre', 'public' => false, 'ecole' => null, 'mandat' => null, 'retour' => null, 'alerteEnTete' => false])
{{-- « entete » remplace le titre quand la page montre d'abord qui et où ; « retour » : ['adresse', 'libelle'], quand la page connaît son chemin. --}}
@php
    // Une page connectée porte le menu de son espace ; les autres gardent l'en-tête du site.
    $cadre = \App\Support\Navigation\Cadre::pour(request(), $mandat, (bool) $public);
    // Le cadre du site, sauf dans une école, l’administration, les cours et les relais, qui ont le leur.
    $relais = request()->routeIs('relais', 'relais.*');
    $commeLeSite = $cadre ? $cadre->espace === 'compte' : ! $relais;
    $siteRacine = rtrim(route('accueil'), '/');
    $aVerifier = auth()->check() && ! $public && config('espaces.hotes');
@endphp
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1{{ $cadre ? ', viewport-fit=cover' : '' }}">
        {{-- Sans quoi un iPhone transforme chaque numéro en lien, même dans un bouton. --}}
        <meta name="format-detection" content="telephone=no">
        <meta name="robots" content="noindex">
        <title>{{ $titre }} · NTanova</title>
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon-48.png" sizes="48x48">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @vite(['resources/css/app.css', 'resources/js/public.js', ...($cadre && ! $commeLeSite ? ['resources/css/page-publique.css', 'resources/js/page-publique.js'] : []), ...($commeLeSite ? ['resources/css/vitrine.css', 'resources/css/compte.css'] : [])])
        @if ($aVerifier)
            <meta name="csrf-token" content="{{ csrf_token() }}">
            @vite('resources/js/app.js')
        @endif
        {{-- Ce qui manque se dit près du bouton, et la ligne quittée se retrouve : dans tous les espaces connectés. --}}
        @if ($cadre)@vite(['resources/js/manque.js', 'resources/js/revenir.js'])@endif
        @if ($errors->any())@vite('resources/js/erreur-visible.js')@endif
    </head>
    <body @class(['app' => $cadre, 'vitrine compte-perso' => $commeLeSite]) @if ($cadre?->espace === 'admin') data-tutoie @endif>
        <a class="evitement" href="#contenu">Aller au contenu</a>
        @if ($commeLeSite)
            <x-public.entete vitrine :racine="$siteRacine" :compte="[route('mon-compte'), 'Mon compte', $cadre !== null]"/>
        @endif
        @if ($cadre)
            @php
                $interventionActive = $mandat?->estIntervention()
                    ? $mandat->intervention
                    : ($cadre->espace === 'ecole' ? \App\Support\InterventionAdmin::active(request(), auth()->user()) : null);
            @endphp
            <x-ui.cadre :cadre="$cadre">
                @if ($interventionActive)
                    <x-bandeau-intervention :intervention="$interventionActive"/>
                @endif
                @include('components.mise-en-page.contenu')
            </x-ui.cadre>
        @elseif ($commeLeSite)
            @include('components.mise-en-page.contenu')
            {{-- Hors du site, la sortie ferme aussi les autres espaces du navigateur. --}}
            @if (auth()->check() && config('espaces.hotes') && request()->getHost() !== config('espaces.hotes.site'))
                <div class="sortie-page"><x-ui.sortie/></div>
            @endif
        @else
            @php
                ['navigation' => $navigation, 'actionDeconnexion' => $actionDeconnexion, 'etendu' => $etendu, 'accueil' => $accueil] = \App\Support\NavigationEspaces::pour(request());
            @endphp
            <header @class(['bandeau', 'bandeau-etendu' => $etendu])>
                <nav class="cadre" aria-label="Navigation principale">
                    <a class="marque" href="{{ $accueil }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
                    <div class="portails">
                        @foreach ($navigation as $lien)
                            <a href="{{ $lien['url'] }}" @if ($lien['courant']) aria-current="{{ $lien['courant'] }}" @endif>{{ $lien['libelle'] }}</a>
                        @endforeach
                    </div>
                    @if (! $etendu)
                        <span class="pays">Congo-Brazzaville</span>
                    @endif
                    <div class="bandeau-actions">
                        <a class="compte" href="{{ route('mon-compte') }}"><x-public.icone nom="compte"/>Mon compte</a>
                        @if ($actionDeconnexion)
                            <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                @csrf
                                <button type="submit" title="Fermer les trois espaces de ce navigateur">Se déconnecter</button>
                            </form>
                        @endif
                    </div>
                    <details class="menu">
                        <summary><x-public.icone nom="menu"/>Menu</summary>
                        <div>
                            @foreach ($navigation as $lien)
                                <a href="{{ $lien['url'] }}" @if ($lien['courant']) aria-current="{{ $lien['courant'] }}" @endif>{{ $lien['libelle'] }}</a>
                            @endforeach
                            <a href="{{ $siteRacine }}/villes/">Villes et quartiers</a>
                            <a href="{{ $siteRacine }}/contact/">Contacter NTanova</a>
                            @if ($actionDeconnexion)
                                <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                    @csrf
                                    <button type="submit">Se déconnecter</button>
                                </form>
                            @endif
                        </div>
                    </details>
                </nav>
            </header>
            @include('components.mise-en-page.contenu')
            <footer class="pied">
                <div class="cadre">
                    <a href="{{ $accueil }}" class="marque"><x-public.marque/>NTanova</a>
                    <nav aria-label="Informations et démarches">
                        <a href="{{ $siteRacine }}/villes/">Villes et quartiers</a>
                        <a href="{{ $siteRacine }}/contribuer/">Contribuer</a>
                        <a href="{{ $siteRacine }}/methode/">Notre méthode</a>
                        <a href="{{ $siteRacine }}/donnees/">Données</a>
                        <a href="{{ $siteRacine }}/a-propos/">À propos</a>
                        <a href="{{ $siteRacine }}/contact/">Contact</a>
                        <a href="{{ $siteRacine }}/confidentialite/">Confidentialité</a>
                        <a href="{{ $siteRacine }}/mentions-legales/">Mentions légales</a>
                    </nav>
                </div>
            </footer>
        @endif
        @if ($commeLeSite)
            @include('accueil.pied', ['racine' => $siteRacine])
        @endif
        @if ($aVerifier)
            <x-coupure/>
        @endif
    </body>
</html>
