@props(['titre', 'public' => false, 'ecole' => null])
@php
    $hote = request()->getHost();
    $hotes = config('espaces.hotes');
    $estAdmin = request()->routeIs('admin', 'admin.*', 'aide.assistance.*', 'aide.acces.*');
    $estEcole = $ecole !== null
        || (is_array($hotes) && ($hotes['ecole'] ?? null) === $hote)
        || request()->routeIs('ecole.*', 'equipe.*', 'fonctions.*', 'accords.*', 'horaires.*', 'aide.direction.*', 'promoteur.*');
    $estRelais = (is_array($hotes) && ($hotes['relais'] ?? null) === $hote)
        || request()->routeIs('relais', 'relais.*');
    $accueil = route('accueil');
    $siteRacine = rtrim($accueil, '/');

    if ($estAdmin) {
        $navigation = [
            [route('admin'), 'Administration', true],
            [$siteRacine.'/ecoles/', 'Écoles et formations', false],
        ];
    } elseif ($estEcole) {
        $navigation = [
            [$siteRacine.'/ecoles/', 'Écoles et formations', false],
            [$hotes ? route('ecole.entree') : route('mon-compte'), 'Espace école', true],
            [$siteRacine.'/pour-les-ecoles/', 'Pour les écoles', false],
        ];
    } elseif ($estRelais) {
        $navigation = [
            [route('relais'), 'Espace relais', true],
            [$siteRacine.'/ecoles/', 'Écoles et formations', false],
        ];
    } else {
        $navigation = [
            [$siteRacine.'/ecoles/', 'Écoles et formations', false],
            [$siteRacine.'/orienter/', 'S’orienter', false],
            [$siteRacine.'/pour-les-ecoles/', 'Pour les écoles', false],
        ];
    }

    $horsHotePublic = auth()->check() && $hotes && $hote !== ($hotes['site'] ?? null);
    $afficherDeconnexion = auth()->check() && (request()->routeIs('mon-compte') || $horsHotePublic);
    $actionDeconnexion = $afficherDeconnexion
        ? ($horsHotePublic
            ? route($hote === ($hotes['ecole'] ?? null) ? 'ecole.deconnexion' : 'relais.deconnexion')
            : route('logout'))
        : null;
@endphp
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $titre }} · NTanova</title>
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon-48.png" sizes="48x48">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @vite(['resources/css/app.css', 'resources/js/public.js'])
        @if (auth()->check() && ! $public && $hotes)
            <meta name="csrf-token" content="{{ csrf_token() }}">
            @vite('resources/js/app.js')
        @endif
    </head>
    <body @class(['annuaire' => $public, 'personnel' => request()->routeIs('mon-compte')])>
        <a class="evitement" href="#contenu">Aller au contenu</a>
        <header class="bandeau">
            <nav class="cadre" aria-label="Navigation principale">
                <a class="marque" href="{{ $accueil }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
                <div class="portails">
                    @foreach ($navigation as [$url, $libelle, $actif])
                        <a href="{{ $url }}" @if ($actif) aria-current="page" @endif>{{ $libelle }}</a>
                    @endforeach
                </div>
                @if (! $estAdmin && ! $estEcole && ! $estRelais)
                    <span class="pays">Congo-Brazzaville</span>
                @endif
                <div class="bandeau-actions">
                    @if (auth()->check())
                        <a class="compte" href="{{ route('mon-compte') }}" @if (request()->routeIs('mon-compte')) aria-current="page" @endif>
                            <x-public.icone nom="compte"/>Mon compte
                        </a>
                        @if ($afficherDeconnexion)
                            <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                @csrf
                                <button type="submit" @if ($horsHotePublic) title="Fermer les trois espaces de ce navigateur" @endif>Se déconnecter</button>
                            </form>
                        @endif
                    @elseif (request()->routeIs('login') && \Illuminate\Support\Facades\Route::has('register'))
                        <a class="compte" href="{{ route('register') }}"><x-public.icone nom="compte"/>Créer un compte</a>
                    @elseif (! request()->routeIs('login'))
                        <a class="compte" href="{{ route('login') }}"><x-public.icone nom="compte"/>Se connecter</a>
                    @endif
                </div>
                <details class="menu">
                    <summary><x-public.icone nom="menu"/>Menu</summary>
                    <div>
                        @foreach ($navigation as [$url, $libelle, $actif])
                            <a href="{{ $url }}" @if ($actif) aria-current="page" @endif>{{ $libelle }}</a>
                        @endforeach
                        <a href="{{ $siteRacine }}/villes/">Villes et quartiers</a>
                        <a href="{{ $hotes ? route('ecole.entree') : route('mon-compte') }}">Espace école</a>
                        <a href="{{ $siteRacine }}/contact/">Contacter NTanova</a>
                        @if ($afficherDeconnexion)
                            <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                @csrf
                                <button type="submit">Se déconnecter</button>
                            </form>
                        @endif
                    </div>
                </details>
            </nav>
        </header>
        @if (config('espaces.simulation') || (app()->isLocal() && ! config('annuaire.indexable')))
            <div class="simulation">Démonstration locale · Données fictives</div>
        @endif
        <main id="contenu" tabindex="-1">
            @unless ($public)
                @if ($ecole)
                    <header class="titre-ecole"><x-rond-ecole :ecole="$ecole"/><h1>{{ $titre }}</h1></header>
                @else
                    <h1>{{ $titre }}</h1>
                @endif
            @endunless
            @if (session('status') && ! $public)
                <p class="statut" role="status">{{ __(session('status')) }}</p>
            @endif
            @if (! $public && $errors->any())
                <p class="erreur" role="alert">{{ $errors->first() }}</p>
            @endif
            {{ $slot }}
        </main>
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
    </body>
</html>
