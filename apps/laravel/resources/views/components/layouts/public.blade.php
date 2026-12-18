{{--
    Le gabarit des pages publiques (PagePublique.astro) : du HTML et du CSS, aucun script. L'en-tête vert et ses trois
    entrées (un <details> pour le menu du téléphone), le pied en quatre groupes, le bouton « Haut ».
    Le compositeur App\View\Composers\GabaritPublic calcule l'adresse canonique, l'entrée allumée et les portes du pied.
    `feuille` : le nom de la feuille propre à la page, dans resources/css/pages/ (accueil, texte…) ; `feuilleAvant` la pose
    avant le socle, quand Astro le fait (styles globaux d'un gabarit, comme PageDeTexte.astro).
    Pas encore porté : renvoi, page privée, page non indexée, image propre à une page, et le script qui montre l'initiale
    de la personne connectée sur « Mon compte » (il lit la session Supabase du navigateur : à décider avec les comptes).
    Liens internes relatifs : route(nom, paramètres, false), PagesAstro pour une page encore servie par Astro.
--}}
@use('App\Routing\PagesAstro')
@props([
    'titre',
    'description',
    'donnees' => null,
    'typeOg' => null,
    'remonter' => true,
    'feuille' => null,
    'feuilleAvant' => false,
])
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ $couleurDeLaBarre }}">
    <title>{{ $titre }}</title>
    <meta name="description" content="{{ $description }}">
    @unless (config('ntanova.indexable'))
        <meta name="robots" content="noindex,nofollow">
    @endunless
    <link rel="canonical" href="{{ $canonique }}">
    <meta property="og:site_name" content="NTanova">
    <meta property="og:locale" content="fr_FR">
    <meta property="og:type" content="{{ $typeOg ?? ($donnees ? 'article' : 'website') }}">
    <meta property="og:title" content="{{ $titre }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonique }}">
    <meta property="og:image" content="{{ rtrim(config('ntanova.site'), '/') }}/partage/ntanova.png">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="NTanova : les écoles près de chez vous">
    <meta name="twitter:card" content="summary_large_image">
    @if ($donnees)
        <script type="application/ld+json">{!! json_encode($donnees, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR) !!}</script>
    @endif
    <link rel="icon" href="/favicon.ico" sizes="16x16 32x32 48x48">
    <link rel="icon" href="/favicon-48.png" type="image/png" sizes="48x48">
    <link rel="icon" href="/icone.svg" type="image/svg+xml" sizes="any">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png" sizes="180x180">
    {{-- La police du texte, préchargée depuis la construction (en développement, Vite la sert avec la feuille). --}}
    @php($policeDuTexte = Vite::isRunningHot() ? '' : Vite::asset('../../public/polices/nunito-sans-latin-400-normal.woff2'))
    @if ($policeDuTexte !== '')
        <link rel="preload" href="{{ $policeDuTexte }}" as="font" type="font/woff2" crossorigin>
    @endif
    {{-- Le socle et la feuille propre à la page (resources/css/pages/) : comme Astro, une page ne charge que ses styles, et dans
         l'ordre où Astro les pose (`feuilleAvant` : la feuille passe avant le socle, qui l'emporte alors à égalité). --}}
    @php($feuilles = $feuille ? ['resources/css/pages/'.$feuille.'.css'] : [])
    @vite($feuilleAvant ? [...$feuilles, 'resources/css/app.css'] : ['resources/css/app.css', ...$feuilles])
</head>
<body>
    <header class="entete sur-marque">
        <div class="cadre entete-cadre">
            <a class="lien-marque" href="{{ route('accueil', absolute: false) }}"><x-marque :taille="21" /><span>NTanova</span></a>
            <nav aria-label="Navigation principale" class="entrees">
                @foreach ($entrees as $entree)
                    <a href="{{ $entree['href'] }}"@if ($entree['courant']) aria-current="page"@endif>{{ $entree['texte'] }}</a>
                @endforeach
            </nav>
            {{-- Le pays : NTanova recense pour le moment le seul Congo-Brazzaville (décision du 08/11/2026). --}}
            <details class="pays">
                <summary class="ville"><x-icone nom="globe" />Congo-Brazzaville<x-icone nom="bas" /></summary>
                <div class="pays-bulle">
                    <p class="pays-titre">Pays</p>
                    <p class="pays-choisi">Congo-Brazzaville<x-icone nom="coche" /></p>
                    <p>Pour le moment, NTanova recense les écoles du Congo-Brazzaville, ville après ville.</p>
                </div>
            </details>
            @if ($espaceEcoleOuvert)
                <a class="lien-compte" href="{{ PagesAstro::MON_COMPTE }}" data-lien-compte><span class="compte-rond" data-compte-rond aria-hidden="true" hidden></span>Mon compte</a>
            @endif
            {{-- Le menu du téléphone : son bouton dit « Menu », puis « Fermer ». Rien n'y est caché qui ne soit ailleurs. --}}
            <details class="menu">
                <summary class="menu-bouton">
                    <span class="menu-ouvrir"><x-icone nom="menu" />Menu</span>
                    <span class="menu-fermer"><x-icone nom="croix" />Fermer</span>
                </summary>
                <div class="menu-panneau">
                    <nav aria-label="Navigation principale" class="menu-entrees">
                        @foreach ($entrees as $entree)
                            <a href="{{ $entree['href'] }}"@if ($entree['courant']) aria-current="page"@endif>{{ $entree['texte'] }}<x-icone nom="suite" /></a>
                        @endforeach
                    </nav>
                    <p class="menu-pays">Congo-Brazzaville. Pour le moment, NTanova recense les écoles du Congo-Brazzaville, ville après ville.</p>
                </div>
            </details>
        </div>
    </header>
    <main class="contenu">
        {{ $slot }}
    </main>
    <footer @class(['pied', 'pied-sous-haut' => $remonter])>
        <div class="cadre pied-cadre">
            <div class="pied-grille">
                <div class="pied-marque">
                    <p class="pied-nom"><x-marque :taille="20" />NTanova</p>
                    <p class="pied-phrase">Les écoles du Congo-Brazzaville. Des informations datées, avec leur origine.</p>
                </div>
                <nav aria-label="NTanova" class="pied-liens">
                    <div class="pied-groupe">
                        <p class="pied-titre" id="pied-chercher">Chercher</p>
                        <ul aria-labelledby="pied-chercher">
                            <li><a href="{{ route('ecoles.index', absolute: false) }}">Les écoles</a></li>
                            <li><a href="{{ PagesAstro::VILLES }}">Toutes les villes</a></li>
                            <li><a href="{{ PagesAstro::ORIENTER }}">S’orienter</a></li>
                        </ul>
                    </div>
                    <div class="pied-groupe">
                        <p class="pied-titre" id="pied-ecoles">Pour les écoles</p>
                        <ul aria-labelledby="pied-ecoles">
                            <li><a href="{{ PagesAstro::POUR_LES_ECOLES }}">Présenter mon école</a></li>
                            <li><a href="{{ PagesAstro::OUTILS }}">Outils en préparation</a></li>
                            <li><a href="{{ $ajouter }}">Ajouter mon école</a></li>
                        </ul>
                    </div>
                    <div class="pied-groupe">
                        <p class="pied-titre" id="pied-comprendre">Comprendre nos informations</p>
                        <ul aria-labelledby="pied-comprendre">
                            <li><a href="{{ PagesAstro::METHODE }}">Fiabilité des informations</a></li>
                            <li><a href="{{ PagesAstro::DONNEES }}">Données de l’annuaire</a></li>
                            @if ($signaler)
                                <li><a href="{{ $signaler }}">Signaler une erreur</a></li>
                            @endif
                        </ul>
                    </div>
                    <div class="pied-groupe">
                        <p class="pied-titre" id="pied-ntanova">NTanova</p>
                        <ul aria-labelledby="pied-ntanova">
                            <li><a href="{{ PagesAstro::A_PROPOS }}">À propos</a></li>
                            <li><a href="{{ $ecrire }}">Contact</a></li>
                            <li><a href="{{ PagesAstro::CONFIDENTIALITE }}">Confidentialité</a></li>
                            <li><a href="{{ route('mentions-legales', absolute: false) }}">Mentions légales</a></li>
                        </ul>
                    </div>
                </nav>
            </div>
            <div class="pied-bas">
                <p>NTanova · Congo-Brazzaville</p>
                <p>Annuaire mis à jour le {{ $misAJourLe }}</p>
            </div>
        </div>
    </footer>
    @if ($remonter)
        <a class="remonter" href="#top"><x-icone nom="bas" /><span>Haut<span class="visuellement-cache"> de la page</span></span></a>
    @endif
</body>
</html>
