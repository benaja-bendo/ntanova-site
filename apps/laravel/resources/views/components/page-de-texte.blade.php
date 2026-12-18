{{--
    Le gabarit des pages de texte de confiance (PageDeTexte.astro) : un titre, un chapeau, des blocs
    `<section class="carte bloc">` et, en bas, ce qui renvoie aux autres. Aucun JavaScript. Styles : resources/css/page-de-texte.css,
    posés avant le socle comme dans Astro : la marge de `.page` (public.css) l'emporte sur celle de `.texte-page` à partir de 48rem.
--}}
@props(['titre', 'description', 'surtitre', 'intitule'])
<x-layouts.public :titre="$titre" :description="$description" feuille="texte" :feuille-avant="true">
    <section class="cadre page texte-page">
        <div class="bloc tete">
            <p class="surtitre-public">{{ $surtitre }}</p>
            <h1>{{ $intitule }}</h1>
            {{ $chapeau ?? '' }}
        </div>
        {{ $slot }}
    </section>
</x-layouts.public>
