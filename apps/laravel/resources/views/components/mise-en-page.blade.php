@props(['titre', 'public' => false, 'ecole' => null])
@php
    $nav = \App\Support\NavigationEspaces::pour(request(), $ecole, (bool) $public);
    $hotes = config('espaces.hotes');
    $accueil = $nav['accueil'];
    $siteRacine = $nav['siteRacine'];
    $navigation = $nav['navigation'];
    $compteCourant = $nav['compteCourant'];
    $afficherDeconnexion = $nav['afficherDeconnexion'];
    $actionDeconnexion = $nav['actionDeconnexion'];
    $horsHotePublic = $nav['horsHotePublic'];
    $afficherPays = $nav['afficherPays'];
    $etendu = $nav['etendu'];
    $aVerifier = auth()->check() && ! $public && $hotes;
@endphp
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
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
    <body @class(['annuaire' => $public, 'personnel' => request()->routeIs('mon-compte')])>
        <a class="evitement" href="#contenu">Aller au contenu</a>
        <header @class(['bandeau', 'bandeau-etendu' => $etendu])>
            <nav class="cadre" aria-label="Navigation principale">
                <a class="marque" href="{{ $accueil }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
                <div class="portails">
                    @foreach ($navigation as $lien)
                        <a href="{{ $lien['url'] }}" @if ($lien['courant']) aria-current="{{ $lien['courant'] }}" @endif>{{ $lien['libelle'] }}</a>
                    @endforeach
                </div>
                @if ($afficherPays)
                    <span class="pays">Congo-Brazzaville</span>
                @endif
                <div class="bandeau-actions">
                    @if (auth()->check())
                        <a class="compte" href="{{ route('mon-compte') }}" @if ($compteCourant) aria-current="{{ $compteCourant }}" @endif>
                            <x-public.icone nom="compte"/>Mon compte
                        </a>
                        @if ($afficherDeconnexion)
                            <form class="bandeau-sortie" method="POST" action="{{ $actionDeconnexion }}">
                                @csrf
                                <button type="submit" @if ($horsHotePublic) title="Fermer les trois espaces de ce navigateur" @endif>Se déconnecter</button>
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
