@if($galerie->isNotEmpty())
    <section id="photos">
        <h2>En images</h2>
        <div class="galerie">
            @foreach($galerie as $photo)
                <a href="{{ route('annuaire.media', [$numero, $photo->public_code, 'grand']) }}" data-photo>
                    <img style="{{ $photo->largeurMontree() }}" alt="{{ $photo->alt_text ?: ($photo->caption ?: 'Photo de '.$nom.' · '.$loop->iteration) }}" width="{{ $photo->width }}" height="{{ $photo->height }}" loading="lazy"
                        src="{{ route('annuaire.media', [$numero, $photo->public_code, 'apercu']) }}">
                    @if($photo->caption)<span>{{ $photo->caption }}</span>@endif
                </a>
            @endforeach
        </div>
    </section>
@endif
<section class="panneau questions">
    <h2>Avant de vous inscrire, demandez</h2>
    <ul id="questions">
        @if(!$cycles || $formations->isEmpty())<li>Quelles classes sont proposées sur ce site cette année ?</li>@endif
        <li>Quels sont les jours et les heures des cours{{ $detail ? ' pour « '.$detail->title.' »' : '' }} ?</li>
        @unless($avecFrais)<li>Quels frais faut-il prévoir, et pour quelle période ?</li>@endunless
        <li>Quand peut-on s’inscrire et quels documents faut-il apporter ?</li>
    </ul>
    <button class="bouton secondaire" type="button" data-copier="questions" hidden>Copier ces questions</button>
    <p class="note" role="status"></p>
</section>
