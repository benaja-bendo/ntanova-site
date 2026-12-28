{{-- Les photos de ce campus seulement ; celle d'en-tête n'est pas répétée. --}}
@if($galerie->isNotEmpty())
    <section id="photos">
        <h2>Le campus en images</h2>
        <div class="galerie">
            @foreach($galerie as $photo)
                <a href="{{ route('annuaire.media', [$numero, $photo->public_code, 'grand']) }}" data-photo data-vignette="{{ route('annuaire.media', [$numero, $photo->public_code, 'vignette']) }}" data-legende="{{ $photo->legende() }}">
                    <img style="{{ $photo->largeurMontree() }}" alt="{{ $photo->alt_text ?: ($photo->caption ?: 'Photo de '.$nom.' · '.$loop->iteration) }}" width="{{ $photo->width }}" height="{{ $photo->height }}" loading="lazy"
                        src="{{ route('annuaire.media', [$numero, $photo->public_code, 'apercu']) }}">
                    <span>{{ $photo->caption ?: 'Agrandir la photo' }}<x-public.icone nom="agrandir"/></span>
                </a>
            @endforeach
        </div>
    </section>
@endif
