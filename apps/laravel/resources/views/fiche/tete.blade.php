{{-- Qui, quel campus, où : à gauche. La façade du campus, entière, à droite. Rien ne s'écrit sur la photo. --}}
@php
    $campus = $site->label && $site->label !== $nom ? $site->label : null;
    $sigle = $ecole->acronym && !Str::contains($nom, $ecole->acronym, true) ? $ecole->acronym : null;
@endphp
<header @class(['fiche-tete', 'compacte' => $choisie])>
    <div @class(['cadre', 'fiche-entete', 'illustree' => $couverture && !$choisie])>
        <div>
            <div @class(['identite', 'bandeau-logo' => $logo && $logo->width > 1.8 * $logo->height])>
                @if($logo)
                    <img class="logo-fiche" style="{{ $logo->largeurMontree() }}" src="{{ route('annuaire.media', [$numero, $logo->public_code, 'apercu']) }}" alt="" width="{{ $logo->width }}" height="{{ $logo->height }}">
                @endif
                <div>
                    @if($campus || $lieu)<p class="campus"><x-public.icone nom="lieu"/>{{ $campus ?? $lieu }}</p>@endif
                    <h1 @class(['nom-long' => mb_strlen($nom) > 42])>{{ $nom }}</h1>
                    @if($campus && $lieu)<p class="doux">{{ $lieu }}</p>@endif
                </div>
            </div>
            <div class="reperes">
                @if($nature = implode(' · ', array_filter([$sigle, implode(', ', $cycles), $type])))<p class="nature"><x-public.icone nom="ecole"/>{{ $nature }}</p>@endif
                @if($resume && !$choisie)<p class="resume">{{ $resume }}</p>@endif
                <p class="preuves">
                    <a class="niveau-lien" href="{{ $racine }}{{ route('methode', absolute: false) }}/#mentions"><x-niveau :niveau="$niveau->niveau"/><span class="hors-ecran"> : comprendre les quatre niveaux</span></a>
                    @if($issueAnnuaire && !$position)
                        <span>Annuaire du ministère · <a href="#source">Adresse à confirmer</a></span>
                    @else
                        <span>{{ $niveau->precision() }}</span>
                    @endif
                    @if($niveau->ligneDeVisite())<span>{{ $niveau->ligneDeVisite() }}</span>@endif
                </p>
            </div>
            @if($position && !$terrain)
                <p class="a-confirmer"><x-public.icone nom="alerte"/><span><strong>Entrée à confirmer.</strong> {{ $telephone ? 'Appelez avant de vous déplacer.' : ($site->landmark ? 'Vérifiez le repère avant de vous déplacer.' : 'Renseignez-vous avant de vous déplacer.') }}</span></p>
            @endif
            @include('fiche.actions')
        </div>
        @if($couverture && !$choisie)
            @php($photos = 1 + $galerie->count())
            <figure @class(['photo-couverture', 'en-hauteur' => $couverture->height > $couverture->width]) style="{{ $couverture->largeurMontree() }}">
                <a href="{{ route('annuaire.media', [$numero, $couverture->public_code, 'grand']) }}" data-photo data-vignette="{{ route('annuaire.media', [$numero, $couverture->public_code, 'vignette']) }}" data-legende="{{ $couverture->legende() }}">
                    <img alt="{{ $couverture->alt_text ?: ($couverture->kind==='signboard'?'Enseigne de ':'Photo de ').$nom }}" width="{{ $couverture->width }}" height="{{ $couverture->height }}" fetchpriority="high"
                        src="{{ route('annuaire.media', [$numero, $couverture->public_code, 'apercu']) }}">
                    <span class="photos-nombre"><x-public.icone :nom="$photos > 1 ? 'photos' : 'agrandir'"/>{{ $photos > 1 ? $photos.' photos' : 'Agrandir' }}</span>
                </a>
                @if($couverture->legende())<figcaption>{{ Str::finish($couverture->legende(), '.') }}</figcaption>@endif
            </figure>
        @endif
    </div>
</header>
