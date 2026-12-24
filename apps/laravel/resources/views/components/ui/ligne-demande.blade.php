@props(['ligne', 'adresse' => null, 'ouverte' => false, 'rouge' => false])
{{-- Une demande dans une liste : l'école, ce qui change, depuis quand et où. Toute la ligne est un seul lien. --}}
<li {{ $attributes->class(['ligne-demande', 'ligne-ouverte' => $ouverte, 'ligne-retrait' => $ligne->retrait]) }} data-demande="{{ $ligne->cle }}">
    <span @class(['ligne-rond', 'ligne-rond-rouge' => $rouge])><x-public.icone :nom="$ligne->icone"/></span>
    <div class="ligne-texte">
        @if ($adresse)
            <a href="{{ $adresse }}" @if ($ouverte) aria-current="true" @endif>{{ $ligne->nom }}</a>
        @else
            <strong>{{ $ligne->nom }}</strong>
        @endif
        <span>{{ $ligne->changement }}</span>
        <span class="ligne-lieu">{{ implode(' · ', array_filter([$ligne->attente(), $ligne->lieu])) }}</span>
        @if ($ligne->etat)<x-ui.etat :ton="$rouge ? 'urgent' : 'attente'">{{ $ligne->etat }}</x-ui.etat>@endif
        @if ($ligne->empechement)<span class="ligne-lieu">{{ $ligne->empechement }}</span>@endif
    </div>
    @if ($adresse)<x-public.icone nom="fleche"/>@endif
</li>
