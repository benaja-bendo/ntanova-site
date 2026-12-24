@props(['titre', 'public' => false, 'ecole' => null, 'mandat' => null, 'retour' => null])
{{-- « entete » remplace le titre quand la page montre d'abord qui et où ; « retour » : ['adresse', 'libelle'], quand la page connaît son chemin. --}}
@php
    // Une page connectée porte le menu de son espace ; les autres gardent l'en-tête du site.
    $cadre = \App\Support\Navigation\Cadre::pour(request(), $mandat, (bool) $public);
    $aVerifier = auth()->check() && ! $public && config('espaces.hotes');
@endphp
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1{{ $cadre ? ', viewport-fit=cover' : '' }}">
        <meta name="robots" content="noindex">
        <title>{{ $titre }} · NTanova</title>
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon-48.png" sizes="48x48">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @vite(['resources/css/app.css', 'resources/js/public.js'])
        @if ($aVerifier)
            <meta name="csrf-token" content="{{ csrf_token() }}">
            @vite('resources/js/app.js')
        @endif
    </head>
    <body @class(['app' => $cadre, 'annuaire' => $public, 'personnel' => request()->routeIs('mon-compte')])>
        <a class="evitement" href="#contenu">Aller au contenu</a>
        @if ($cadre)
            <x-ui.cadre :cadre="$cadre">
                @include('components.mise-en-page.contenu')
            </x-ui.cadre>
        @else
            @php
                ['navigation' => $navigation, 'actionDeconnexion' => $actionDeconnexion, 'etendu' => $etendu, 'accueil' => $accueil, 'siteRacine' => $siteRacine] = \App\Support\NavigationEspaces::pour(request());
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
                        @if (auth()->check())
                            <a class="compte" href="{{ route('mon-compte') }}">
                                <x-public.icone nom="compte"/>Mon compte
                            </a>
                            @if ($actionDeconnexion)
                                <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                    @csrf
                                    <button type="submit" title="Fermer les trois espaces de ce navigateur">Se déconnecter</button>
                                </form>
                            @endif
                        @elseif (request()->routeIs('two-factor.login'))
                            {{-- Identifiant déjà vérifié : ne pas afficher « Se connecter » dans le bandeau. --}}
                        @elseif (request()->routeIs('login') && \Illuminate\Support\Facades\Route::has('register'))
                            <a class="compte" href="{{ route('register') }}"><x-public.icone nom="compte"/>Créer un compte</a>
                        @elseif (! request()->routeIs('login'))
                            <a class="compte" href="{{ route('login') }}"><x-public.icone nom="compte"/>Se connecter</a>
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
        @if ($aVerifier)
            {{-- Montré par app.js à la place du dossier, quand l'accès ne peut pas être vérifié. --}}
            <template id="coupure">
                <section class="coupure" role="alert">
                    <p class="marque"><x-public.marque/>NTanova</p>
                    <h2>Connexion lente ou coupée</h2>
                    <p>Votre page est masquée le temps de vérifier votre accès. Regardez votre connexion, puis réessayez.</p>
                    <p>Gardez cet onglet ouvert pour ne pas perdre un texte commencé.</p>
                    <button type="button">Réessayer</button>
                </section>
            </template>
        @endif
    </body>
</html>
