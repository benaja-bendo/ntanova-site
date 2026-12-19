@props(['titre', 'public' => false, 'ecole'=>null])
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $titre }} · NTanova</title>
        @vite('resources/css/app.css')
        @if (auth()->check() && ! $public && config('espaces.hotes'))
            <meta name="csrf-token" content="{{ csrf_token() }}">
            @vite('resources/js/app.js')
        @endif
        @if (request()->routeIs('annuaire.fiche'))
            @vite('resources/js/partage.js')
        @endif
    </head>
    <body @class(['annuaire'=>$public,'personnel'=>request()->routeIs('mon-compte')])>
        <a class="evitement" href="#contenu">Aller au contenu</a>
        <header class="entete">
            <nav aria-label="Navigation principale">
                <a class="marque" href="{{ route('accueil') }}">NTanova<span aria-hidden="true">.</span></a>
                @if ($public && config('espaces.hotes'))
                    <a class="porte-ecole" href="{{ route('ecole.entree') }}">Mon école</a>
                @endif
                @if (! auth()->check() && !request()->routeIs('login'))
                    <a href="{{ route('login') }}">Se connecter</a>
                @elseif (request()->routeIs('login'))
                    <a href="{{ route('annuaire') }}/">Les écoles</a>
                @elseif (request()->routeIs('mon-compte'))
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="secondaire mt-0 mr-0">Se déconnecter</button></form>
                @else
                    <a href="{{ route('mon-compte') }}">Mon compte</a>
                    @if (auth()->check() && config('espaces.hotes') && request()->getHost() !== config('espaces.hotes.site'))
                        <form class="sortie" method="post" action="{{ route(request()->getHost() === config('espaces.hotes.ecole') ? 'ecole.deconnexion' : 'relais.deconnexion') }}">
                            @csrf
                            <button type="submit" title="Fermer les trois espaces de ce navigateur">Se déconnecter</button>
                        </form>
                    @endif
                @endif
            </nav>
        </header>
        <main id="contenu">
            @unless($public)
                @if($ecole)
                    <header class="titre-ecole"><x-rond-ecole :ecole="$ecole"/><h1>{{ $titre }}</h1></header>
                @else
                    <h1>{{ $titre }}</h1>
                @endif
            @endunless
            @if (session('status') && ! $public)
                <p class="statut" role="status">{{ __(session('status')) }}</p>
            @endif
            @if (!$public && $errors->any())
                <p class="erreur" role="alert">{{ $errors->first() }}</p>
            @endif
            {{ $slot }}
        </main>
    </body>
</html>
