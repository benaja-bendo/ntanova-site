@props([
    'titre', 'description', 'rubrique' => null, 'assets' => [], 'indexable' => true,
    'canonique' => null, 'donnees' => null, 'image' => null,
    'accueil' => false, 'racine' => '', 'avant' => null, 'vitrine' => false,
])
{{-- « avant » : une page privée rendue comme la page publique (aperçu) ; ce bandeau dit où l'on est, et l'accès se revérifie. --}}
{{-- « vitrine » : le cadre refait (en-tête crème, grand pied). L’accueil en fait partie. --}}
@php
    use App\Support\AdressesPubliques;
    $vitrine = $vitrine || $accueil;
    $canonique ??= AdressesPubliques::absolue(trim(request()->path(), '/').'/');
    $image ??= AdressesPubliques::absolue('partage/ntanova.png');
    // Un aperçu privé s’ouvre avec un compte : rien à proposer.
    $proposerConnexion = $vitrine && ! $avant && ! request()->hasCookie(config('session.cookie'));
    $navigation = [
        'ecoles' => [$racine.'/ecoles/', 'Écoles et formations'],
        'orienter' => [$racine.'/orienter/', 'S’orienter'],
        'directions' => [$racine.'/pour-les-ecoles/', 'Pour les écoles'],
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
    @if($canonique)<link rel="canonical" href="{{ $canonique }}">@endif
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon-48.png" sizes="48x48">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta property="og:locale" content="fr_CG">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="NTanova">
    <meta property="og:title" content="{{ $titre }}">
    <meta property="og:description" content="{{ $description }}">
    @if($canonique)<meta property="og:url" content="{{ $canonique }}">@endif
    <meta property="og:image" content="{{ $image }}">
    <meta property="og:image:alt" content="{{ $titre }}">
    <meta name="twitter:card" content="summary_large_image">
    @if($donnees)
        <script type="application/ld+json">{!! Illuminate\Support\Js::encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif
    @vite(['resources/css/public.css', 'resources/js/public.js', ...($vitrine ? ['resources/css/vitrine.css'] : []), ...$assets])
    @stack('head')
    @if($avant)
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @vite('resources/js/app.js')
    @endif
</head>
<body {{ $attributes->class(['vitrine' => $vitrine, 'accueil' => $accueil]) }}>
    <a href="#contenu" class="evitement">Aller au contenu</a>
    <header class="bandeau">
        <nav class="cadre" aria-label="Navigation principale">
            <a class="marque" href="{{ route('accueil') }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
            <div class="portails">
                @foreach($navigation as $cle => [$url, $libelle])
                    <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
                @endforeach
            </div>
            {{-- Le site public ne démarre pas de session. Seul Mon compte vérifie les accès. --}}
            @if($proposerConnexion)
                <a class="compte" href="{{ route('mon-compte') }}"><x-public.icone nom="compte"/>Connexion</a>
                <a class="inscription" href="{{ route('register') }}">Créer un compte</a>
            @else
                @unless($vitrine)<span class="pays">Congo-Brazzaville</span>@endunless
                <a class="compte" href="{{ route('mon-compte') }}"><x-public.icone nom="compte"/>Mon compte</a>
            @endif
            <details class="menu">
                {{-- Le cadre refait montre une croix quand le menu est ouvert. --}}
                <summary><x-public.icone nom="menu"/>@if($vitrine)<x-public.icone nom="fermer"/>@endif<span>Menu</span></summary>
                <div>
                    @foreach($navigation as $cle => [$url, $libelle])
                        <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
                    @endforeach
                    <a href="{{ $racine }}/villes/">Villes et quartiers</a>
                    <a href="{{ Illuminate\Support\Facades\Route::has('ecole.entree') ? route('ecole.entree') : route('mon-compte') }}">Espace école</a>
                    @if($proposerConnexion)
                        <a href="{{ route('register') }}">Créer un compte</a>
                    @endif
                    <a href="{{ $racine }}/contact/">Contacter NTanova</a>
                </div>
            </details>
        </nav>
    </header>
    @if(config('espaces.simulation') || (app()->isLocal() && !config('annuaire.indexable')))
        <div class="simulation">Démonstration locale · Données fictives</div>
    @endif
    {{ $avant }}
    <main id="contenu" tabindex="-1">
        {{ $slot }}
    </main>
    @if($vitrine)
        @include('accueil.pied')
    @else
    <footer class="pied">
        <div class="cadre">
            <a href="{{ $racine }}/" class="marque"><x-public.marque/>NTanova</a>
            <nav aria-label="Informations et démarches">
                <a href="{{ $racine }}/villes/">Villes et quartiers</a>
                <a href="{{ $racine }}/contribuer/">Contribuer</a>
                <a href="{{ $racine }}/methode/">Notre méthode</a>
                <a href="{{ $racine }}/donnees/">Données</a>
                <a href="{{ $racine }}/a-propos/">À propos</a>
                <a href="{{ $racine }}/contact/">Contact</a>
                <a href="{{ $racine }}/confidentialite/">Confidentialité</a>
                <a href="{{ $racine }}/mentions-legales/">Mentions légales</a>
            </nav>
        </div>
    </footer>
    @endif
    @if($avant)<x-coupure/>@endif
</body>
</html>
