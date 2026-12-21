@props([
    'titre', 'description', 'rubrique' => null, 'assets' => [], 'indexable' => true,
    'canonique' => null, 'donnees' => null, 'image' => null,
])
@php
    use App\Support\AdressesPubliques;
    $canonique ??= AdressesPubliques::absolue(trim(request()->path(), '/').'/');
    $image ??= AdressesPubliques::absolue('partage/ntanova.png');
    $navigation = [
        'ecoles' => ['/ecoles/', 'Écoles et formations'],
        'orienter' => ['/orienter/', 'S’orienter'],
        'directions' => ['/pour-les-ecoles/', 'Pour les écoles'],
    ];
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titre }} · NTanova</title>
    <meta name="description" content="{{ $description }}">
    @unless($indexable && AdressesPubliques::indexable())<meta name="robots" content="noindex">@endunless
    <link rel="canonical" href="{{ $canonique }}">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon-48.png" sizes="48x48">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta property="og:locale" content="fr_CG">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="NTanova">
    <meta property="og:title" content="{{ $titre }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonique }}">
    <meta property="og:image" content="{{ $image }}">
    <meta property="og:image:alt" content="{{ $titre }}">
    <meta name="twitter:card" content="summary_large_image">
    @if($donnees)
        <script type="application/ld+json">{!! Illuminate\Support\Js::encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif
    @vite(['resources/css/public.css', 'resources/js/public.js', ...$assets])
    @stack('head')
</head>
<body>
    <a href="#contenu" class="evitement">Aller au contenu</a>
    <header class="bandeau">
        <nav class="cadre" aria-label="Navigation principale">
            <a class="marque" href="{{ route('accueil') }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
            <div class="portails">
                @foreach($navigation as $cle => [$url, $libelle])
                    <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
                @endforeach
            </div>
            <span class="pays">Congo-Brazzaville</span>
            <a class="compte" href="{{ route('mon-compte') }}"><x-public.icone nom="compte"/>Mon compte</a>
            <details class="menu">
                <summary><x-public.icone nom="menu"/>Menu</summary>
                <div>
                    @foreach($navigation as $cle => [$url, $libelle])
                        <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
                    @endforeach
                    <a href="/villes/">Villes et quartiers</a>
                    <a href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Espace école</a>
                    <a href="/contact/">Contacter NTanova</a>
                </div>
            </details>
        </nav>
    </header>
    @if(config('espaces.simulation') || (app()->isLocal() && !config('annuaire.indexable')))
        <div class="simulation">Démonstration locale · Données fictives</div>
    @endif
    <main id="contenu" tabindex="-1">
        {{ $slot }}
    </main>
    <footer class="pied">
        <div class="cadre">
            <a href="/" class="marque"><x-public.marque/>NTanova</a>
            <nav aria-label="Informations et démarches">
                <a href="/villes/">Villes et quartiers</a>
                <a href="/contribuer/">Contribuer</a>
                <a href="/methode/">Notre méthode</a>
                <a href="/donnees/">Données</a>
                <a href="/a-propos/">À propos</a>
                <a href="/contact/">Contact</a>
                <a href="/confidentialite/">Confidentialité</a>
                <a href="/mentions-legales/">Mentions légales</a>
            </nav>
        </div>
    </footer>
</body>
</html>
