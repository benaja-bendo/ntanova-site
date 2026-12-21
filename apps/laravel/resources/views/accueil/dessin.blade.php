<figure class="dessin-congo">
    <svg viewBox="0 0 455 510" aria-hidden="true" focusable="false">
        <defs>
            <pattern id="points" width="9" height="9" patternUnits="userSpaceOnUse">
                <circle cx="4.5" cy="4.5" r="2.25" fill="currentColor"/>
            </pattern>
        </defs>
        {{-- Contour illustratif du canevas NTanova, repris de src/modele/carte-accueil.ts. --}}
        <polygon points="36.5,412.5 40.0,395.0 55.0,380.0 60.0,365.0 67.5,350.0 80.0,335.0 95.0,327.5 110.0,312.5 125.0,317.5 135.0,335.0 165.0,332.5 185.0,337.5 205.0,315.0 205.0,275.0 202.5,240.0 200.0,205.0 195.0,185.0 195.0,160.0 187.5,146.0 142.5,152.5 142.5,106.5 205.0,107.5 230.0,112.5 245.0,117.5 265.0,125.0 282.5,134.5 287.5,120.0 290.0,104.0 305.0,70.0 310.0,42.5 330.0,37.5 355.0,32.5 390.0,35.0 411.0,41.0 407.5,60.0 397.5,85.0 383.5,113.0 383.5,134.0 377.5,165.0 370.0,190.0 367.5,220.0 362.5,242.5 340.0,265.0 320.0,277.5 302.5,302.5 291.0,322.5 290.0,345.0 289.0,374.0 275.0,392.5 260.0,416.0 252.5,422.5 244.0,430.0 232.5,442.5 220.0,452.5 202.5,460.0 180.0,456.0 155.0,454.0 134.0,447.5 122.5,436.0 107.5,437.5 92.5,455.0 81.5,466.0 73.0,454.0 62.5,442.5 50.0,427.5 36.5,412.5" fill="url(#points)"/>
    </svg>
    @foreach($points as $point)
        <a href="{{ $point['ville']['lien'] }}" class="point-ville {{ $point['y'] > 58 && $point['x'] > 45 ? 'en-bas' : ($point['x']>66?'a-gauche':'') }}"
            style="left:{{ $point['x'] }}%;top:{{ $point['y'] }}%">
            <span>{{ $point['ville']['nom'] }}</span>
        </a>
    @endforeach
    <img alt="" class="famille" width="252" height="300" src="/dessins/accueil-famille.svg">
</figure>
