{{-- Seulement les parties présentes plus bas. --}}
<nav class="sections" aria-label="Sections de la page">
    <div class="cadre">
        <a href="#cours" aria-current="location">{{ $formations->isNotEmpty() ? 'Formations' : 'Niveaux' }}</a>
        @if($avecFrais)<a href="#frais">Frais</a>@endif
        @if($inscriptions->isNotEmpty() || $echeance)<a href="#inscriptions">Inscription</a>@endif
        @if($capacites)<a href="#classes">Places</a>@endif
        @if($galerie->isNotEmpty())<a href="#photos">Photos</a>@endif
        <a href="#lieu">Adresse</a>
        @if($autres->isNotEmpty())<a href="#sites">Sites</a>@endif
    </div>
</nav>
