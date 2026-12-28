@props(['titre', 'chemin' => [], 'courant', 'dessin' => null])
{{-- L’ouverture des pages d’orientation : où l’on est, le titre, une phrase et un dessin. --}}
<header class="or-intro">
    <div class="cadre">
        <nav class="chemin" aria-label="Fil d’Ariane">
            @foreach(['Accueil' => route('accueil'), ...$chemin] as $libelle => $lien)
                <a href="{{ $lien }}">{{ $libelle }}</a>
            @endforeach
            <span aria-current="page">{{ $courant }}</span>
        </nav>
        <div class="or-titre">
            <div>
                <h1>{{ $titre }}</h1>
                {{ $slot }}
            </div>
            {{ $image ?? '' }}
            @if($dessin)
                <img src="/build/assets/orientation/{{ $dessin }}.svg" width="280" height="200" alt="">
            @endif
        </div>
    </div>
</header>
