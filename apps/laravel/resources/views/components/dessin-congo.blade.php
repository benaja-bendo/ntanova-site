{{--
    Le dessin de l'accueil (DessinCongo.astro) : le Congo-Brazzaville en points, un point jaune là où une école publiée a sa
    fiche, une étiquette par ville (un vrai lien vers sa page), et la famille du canevas. Ni carte interactive, ni script.
    Pas encore porté : la variante « seul » de « Toutes les villes ».
--}}
@use('App\Metier\Annuaire\Accueil\CarteDeLAccueil')
@use('App\Routing\PagesAstro')
@props(['carte', 'jour', 'id' => 'congo'])
@php([$x0, $y0, $largeur, $hauteur] = array_map(CarteDeLAccueil::nombre(...), $carte->boite))
<figure class="dessin-congo">
    <div class="dessin-cadre" style="aspect-ratio: {{ $largeur }} / {{ $hauteur }}">
        <svg class="dessin-carte" viewBox="{{ $x0 }} {{ $y0 }} {{ $largeur }} {{ $hauteur }}" aria-hidden="true" focusable="false">
            <defs>
                <pattern id="{{ $id }}-trame" width="{{ CarteDeLAccueil::nombre($carte->pas) }}" height="{{ CarteDeLAccueil::nombre($carte->pas) }}" x="{{ CarteDeLAccueil::nombre(-$carte->pas / 2) }}" y="{{ CarteDeLAccueil::nombre(-$carte->pas / 2) }}" patternUnits="userSpaceOnUse">
                    <circle class="dessin-trame" cx="{{ CarteDeLAccueil::nombre($carte->pas / 2) }}" cy="{{ CarteDeLAccueil::nombre($carte->pas / 2) }}" r="{{ CarteDeLAccueil::nombre($carte->rayon) }}"></circle>
                </pattern>
                <clipPath id="{{ $id }}-pays"><polygon points="{{ $carte->contour }}"></polygon></clipPath>
            </defs>
            <rect x="{{ $x0 }}" y="{{ $y0 }}" width="{{ $largeur }}" height="{{ $hauteur }}" fill="url(#{{ $id }}-trame)" clip-path="url(#{{ $id }}-pays)"></rect>
            @foreach ($carte->points as $point)
                <circle class="dessin-ecoles" cx="{{ CarteDeLAccueil::nombre($point->x) }}" cy="{{ CarteDeLAccueil::nombre($point->y) }}" r="{{ CarteDeLAccueil::nombre($point->r) }}"></circle>
            @endforeach
        </svg>
        {{-- Un cercle part de chaque ville : une vague d'une ville à l'autre, puis le calme (retours du fondateur, 26/11). --}}
        @foreach ($carte->villes as $rang => $ville)
            <span class="dessin-pouls" aria-hidden="true" style="left: {{ CarteDeLAccueil::nombre($ville->gauche) }}%; top: {{ CarteDeLAccueil::nombre($ville->haut) }}%; --retard: {{ CarteDeLAccueil::nombre(0.6 + min($rang, 5) * 0.5) }}s"></span>
        @endforeach
        @foreach ($carte->villes as $ville)
            <a class="dessin-ville dessin-{{ $ville->place }}" href="{{ PagesAstro::lieu($ville->slug) }}" style="left: {{ CarteDeLAccueil::nombre($ville->gauche) }}%; top: {{ CarteDeLAccueil::nombre($ville->haut) }}%"><b>{{ $ville->nom }}</b><span>{{ $ville->compte() }}</span></a>
        @endforeach
        <img class="dessin-famille" src="/dessins/accueil-famille.svg" alt="" width="252" height="300" decoding="async">
    </div>
    <figcaption class="dessin-legende">
        <span class="dessin-pastille" aria-hidden="true"></span>
        <span>Un point jaune&nbsp;: au moins une école y a sa fiche.<span class="dessin-jour">Nombres au {{ $jour }}.</span></span>
    </figcaption>
</figure>
