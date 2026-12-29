@props([
    'titre', 'description', 'rubrique' => null, 'assets' => [], 'indexable' => true,
    'canonique' => null, 'donnees' => null, 'image' => null,
    'accueil' => false, 'racine' => '', 'avant' => null, 'vitrine' => false, 'compte' => null,
])
{{-- « avant » : une page privée rendue comme la page publique (aperçu) ; ce bandeau dit où l'on est, et l'accès se revérifie. --}}
{{-- « vitrine » : le cadre refait (en-tête crème, grand pied). L’accueil en fait partie. --}}
{{-- « compte » : [adresse, libellé, courant], pour une page qui sait qui est là ; false n’affiche rien. --}}
@php
    use App\Support\AdressesPubliques;
    use App\Support\Demonstration;
    $vitrine = $vitrine || $accueil;
    $canonique ??= AdressesPubliques::absolue(trim(request()->path(), '/').'/');
    $image ??= AdressesPubliques::absolue('partage/ntanova.png');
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
    <x-public.entete :$rubrique :$racine :$vitrine :$compte/>
    @if(Demonstration::locale())
        <div class="simulation">Démonstration locale · Données fictives</div>
    @endif
    {{ $avant }}
    <main id="contenu" tabindex="-1">
        {{ $slot }}
    </main>
    @if (! $avant && ($etape = App\Actions\Trafic\ParcoursPublic::etape(request())))
        <details class="cadre" data-parcours="{{ $etape }}" hidden>
            <summary>Mesure des passages entre les pages · <span data-etat-parcours></span></summary>
            <p>Avec votre accord, nous comptons les passages entre deux étapes, par exemple de la recherche à une page d’école. Cet onglet garde la catégorie de la dernière étape et l’heure d’expiration du choix. La mesure s’arrête après 30 minutes sans nouvelle étape. Aucun nom, texte de recherche ou numéro d’école n’est envoyé avec ces passages.</p>
            <p>Ce choix est facultatif. Vous pouvez le modifier ici à tout moment. <a href="/confidentialite/#visiteurs">Comment sont comptées les visites</a></p>
            <p><button class="bouton secondaire" type="button" data-choix-parcours>Autoriser dans cet onglet</button></p>
            <p role="status" class="note" data-message-parcours></p>
        </details>
    @endif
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
