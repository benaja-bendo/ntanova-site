@props(['titre', 'intro' => null, 'saisie' => true, 'espaceEcole' => false])
{{-- Entrer, créer un compte, retrouver son accès : cadre du site public, ou habillage pro dédié quand on vient de l’espace écoles. --}}
@if ($espaceEcole)
@php($siteRacine = rtrim(route('accueil'), '/'))
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $titre }} · Espace écoles · NTanova</title>
    <meta name="description" content="Connexion sécurisée à votre espace établissement NTanova.">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon-48.png" sizes="48x48">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    @vite(['resources/css/public.css', 'resources/css/vitrine.css', 'resources/css/acces.css', 'resources/js/public.js', 'resources/js/acces.js', ...($errors->any() ? ['resources/js/erreur-visible.js'] : [])])
</head>
<body class="vitrine acces acces-pro">
    <a href="#contenu" class="evitement">Aller au contenu</a>
    <header class="pro-entete">
        <div class="pro-entete-inner">
            <a class="pro-marque" href="{{ config('espaces.hotes.ecole') ? route('ecole.bienvenue') : $siteRacine.'/' }}">
                <x-public.marque/>
                <span>NTanova</span>
                <span class="pro-badge">Espace écoles</span>
            </a>
            <a class="pro-retour-site" href="{{ $siteRacine }}/">Annuaire public <span aria-hidden="true">→</span></a>
        </div>
    </header>
    @if(App\Support\Demonstration::locale())
        <div class="simulation">Démonstration locale · Données fictives</div>
    @endif
    <main id="contenu" tabindex="-1" class="pro-main">
        <div class="pro-grille">
            <aside class="pro-panneau" aria-label="Présentation de l’espace écoles">
                <p class="pro-eyebrow">Espace établissement</p>
                <h2>Gérez votre établissement sur NTanova.</h2>
                <p class="pro-lead">Retrouvez votre page publique, vos échanges avec les parents et la gestion de votre équipe.</p>
                <ul class="pro-points">
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="coche"/></span>
                        <div>
                            <strong>Mise à jour directe</strong>
                            <span>Vos modifications paraissent aussitôt sur la fiche publique de votre école.</span>
                        </div>
                    </li>
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="message"/></span>
                        <div>
                            <strong>Boîte de questions familles</strong>
                            <span>Centralisez les demandes des parents en un seul endroit.</span>
                        </div>
                    </li>
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="acces"/></span>
                        <div>
                            <strong>Accès nominatifs et sécurisés</strong>
                            <span>Chaque collaborateur dispose de son propre compte et de droits précis.</span>
                        </div>
                    </li>
                </ul>
                <p class="pro-pied-panneau">Compte unique NTanova · Congo-Brazzaville</p>
            </aside>
            <div class="pro-carte-col">
                <div class="pro-carte acces-page acces-page-pro">
                    <h1 class="pro-form-titre">{{ $titre }}</h1>
                    @if($intro)<p class="acces-intro">{{ $intro }}</p>@endif
                    @if($saisie && App\Support\Demonstration::active())
                        <p class="acces-note"><strong>Démonstration</strong> · Utilisez uniquement des informations fictives.</p>
                    @endif
                    @if(session('status'))<x-ui.message ton="succes" role="status">{{ __(session('status')) }}</x-ui.message>@endif
                    {{ $slot }}
                </div>
            </div>
        </div>
    </main>
    <footer class="pro-pied">
        <div class="pro-pied-inner">
            <span>NTanova · Espace écoles</span>
            <nav aria-label="Liens utiles">
                <a href="{{ $siteRacine }}/confidentialite/">Confidentialité</a>
                <a href="{{ $siteRacine }}/contact/">Contacter NTanova</a>
            </nav>
        </div>
    </footer>
</body>
</html>
@else
<x-public.page vitrine class="acces" :titre="$titre" description="Votre compte personnel NTanova." :indexable="false" :canonique="false"
    :compte="match (true) { auth()->check() => null, request()->routeIs('login', 'two-factor.login') => false, default => [route('login'), 'Se connecter', false] }"
    :assets="['resources/css/acces.css', 'resources/js/acces.js', ...($errors->any() ? ['resources/js/erreur-visible.js'] : [])]">
    <div @class(['acces-page', 'acces-entree' => request()->routeIs('login')])>
        <header class="acces-tete">
            <h1>{{ $titre }}</h1>
            <img src="/build/assets/livre-transparent-480.webp" width="480" height="432" alt="" fetchpriority="low">
        </header>
        @if($intro)<p class="acces-intro">{{ $intro }}</p>@endif
        @if($saisie && App\Support\Demonstration::active())
            <p class="acces-note"><strong>Démonstration</strong> · Utilisez uniquement des informations fictives.</p>
        @endif
        @if(session('status'))<x-ui.message ton="succes" role="status">{{ __(session('status')) }}</x-ui.message>@endif
        {{ $slot }}
    </div>
</x-public.page>
@endif
