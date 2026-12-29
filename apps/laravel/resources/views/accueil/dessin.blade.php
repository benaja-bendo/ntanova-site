<figure class="dessin-congo">
    <svg viewBox="{{ implode(' ', App\Actions\Recherche\PlacerLesNoms::VUE) }}" role="group" aria-label="Choisir une ville sur le dessin du Congo">
        <defs>
            <pattern id="points" width="8" height="8" patternUnits="userSpaceOnUse">
                <circle cx="4" cy="4" r="2.15" fill="currentColor"/>
            </pattern>
        </defs>
        {{-- Contour illustratif du canevas NTanova, repris de src/modele/carte-accueil.ts. --}}
        <polygon points="36.5,412.5 40.0,395.0 55.0,380.0 60.0,365.0 67.5,350.0 80.0,335.0 95.0,327.5 110.0,312.5 125.0,317.5 135.0,335.0 165.0,332.5 185.0,337.5 205.0,315.0 205.0,275.0 202.5,240.0 200.0,205.0 195.0,185.0 195.0,160.0 187.5,146.0 142.5,152.5 142.5,106.5 205.0,107.5 230.0,112.5 245.0,117.5 265.0,125.0 282.5,134.5 287.5,120.0 290.0,104.0 305.0,70.0 310.0,42.5 330.0,37.5 355.0,32.5 390.0,35.0 411.0,41.0 407.5,60.0 397.5,85.0 383.5,113.0 383.5,134.0 377.5,165.0 370.0,190.0 367.5,220.0 362.5,242.5 340.0,265.0 320.0,277.5 302.5,302.5 291.0,322.5 290.0,345.0 289.0,374.0 275.0,392.5 260.0,416.0 252.5,422.5 244.0,430.0 232.5,442.5 220.0,452.5 202.5,460.0 180.0,456.0 155.0,454.0 134.0,447.5 122.5,436.0 107.5,437.5 92.5,455.0 81.5,466.0 73.0,454.0 62.5,442.5 50.0,427.5 36.5,412.5" fill="url(#points)" aria-hidden="true"/>
        @foreach($points as ['x' => $x, 'y' => $y, 'ville' => $ville, 'cartouche' => $c])
            @php($critereLieu = array_key_first($ville['criteres'] ?? []) ?? 'ville')
            <a class="point-ville" href="{{ $ville['lien'] }}" data-lieu="{{ $ville['chemin'] }}" data-ville="{{ $ville['nom'] }}" data-cle="{{ $ville['cle'] }}" data-critere="{{ $critereLieu }}"
                aria-label="{{ $ville['nom'] }} · {{ $ville['total'] }} {{ $ville['total'] > 1 ? 'sites' : 'site' }}">
                <line x1="{{ $x }}" y1="{{ $y }}" x2="{{ $c['x'] }}" y2="{{ $c['y'] }}"/>
                <circle class="halo" cx="{{ $x }}" cy="{{ $y }}" r="11"/>
                <circle class="pastille" cx="{{ $x }}" cy="{{ $y }}" r="5.1"/>
                <rect x="{{ $c['x'] - $c['largeur'] / 2 }}" y="{{ $c['y'] - $c['hauteur'] / 2 }}" width="{{ $c['largeur'] }}" height="{{ $c['hauteur'] }}" rx="8"/>
                <text x="{{ $c['x'] }}" y="{{ $c['y'] + 7 }}">{{ $ville['nom'] }}</text>
            </a>
        @endforeach
    </svg>
</figure>
