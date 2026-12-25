@use('App\Support\Enseignement')
<aside>
    <section class="panneau" id="lieu">
        <h2>Où le trouver</h2>
        @if($site->landmark)<p><strong>{{ $site->landmark }}</strong></p>@endif
        @if($lieu)<p>{{ $lieu }}</p>@endif
        @if(!$lieu && !$site->landmark && !$position)<p>Demandez un repère précis avant de vous déplacer.</p>@endif
        @if($position)
            @if($origine)<p class="note">{{ $origine }}@if($site->located_at) le {{ Enseignement::date($site->located_at) }}@endif.</p>@endif
            @if(!$terrain)<p class="note">Confirmez l’entrée avant de partir.</p>@endif
            {{-- Avant la mise en ligne, la carte ne connaît pas encore cette école. --}}
            @unless($horsLigne ?? false)<a class="bouton secondaire" href="{{ route('annuaire') }}/?vue=carte&amp;ecole={{ $numero }}"><x-public.icone nom="carte"/>Voir sur la carte</a>@endunless
            @if($terrain)
                <a class="lien-icone" rel="noreferrer" href="https://www.google.com/maps/dir/?api=1&amp;destination={{ $site->latitude }},{{ $site->longitude }}" data-mesure-contact>Itinéraire sur Google Maps</a>
            @endif
        @endif
    </section>
    @if($autres->isNotEmpty())
        <section class="panneau" id="sites">
            <h2>{{ $autres->count() === 1 ? 'L’autre site' : 'Les autres sites' }}</h2>
            <p class="note">Les cours, les tarifs et les contacts peuvent changer d’un site à l’autre.</p>
            @foreach($autres as $autre)
                <a class="lien-icone" href="{{ $autre->adressePublique() }}/">{{ implode(' · ', array_unique(array_filter([$autre->label, $autre->district, $autre->city]))) ?: 'Site nº '.$autre->public_number }} <x-public.icone nom="fleche"/></a>
            @endforeach
        </section>
    @endif
</aside>
