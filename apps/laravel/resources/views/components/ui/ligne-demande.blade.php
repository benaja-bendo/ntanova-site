@props(['ligne', 'adresse' => null, 'ouverte' => false, 'rouge' => false, 'premiere' => false, 'dossier' => false])
{{-- Une demande dans une liste : l'école, ce qui change, depuis quand et où. Toute la ligne est un seul lien. Dans un « dossier », l'école est déjà dite. --}}
<li {{ $attributes->class(['ligne-demande', 'ligne-ouverte' => $ouverte, 'ligne-premiere' => $premiere]) }} id="ligne-{{ $ligne->cle }}" data-demande="{{ $ligne->cle }}">
    <span @class(['ligne-rond', 'ligne-rond-rouge' => $rouge])><x-public.icone :nom="$ligne->icone"/></span>
    <div class="ligne-texte">
        @if ($premiere)<span class="au-telephone a-faire">À faire en premier</span>@endif
        @if ($adresse)
            <a href="{{ $adresse }}" @if ($ouverte) aria-current="true" @endif>{{ $dossier ? $ligne->changement : $ligne->nom }}</a>
        @else
            <strong>{{ $ligne->nom }}</strong>
        @endif
        @unless ($dossier)<span>{{ $ligne->changement }}</span>@endunless
        <span class="ligne-lieu">{{ implode(' · ', array_filter([$ligne->attente(), $dossier ? null : $ligne->lieu])) }}</span>
        @if ($ligne->etat)<x-ui.etat :ton="$rouge ? 'urgent' : 'attente'">{{ $ligne->etat }}</x-ui.etat>@endif
        @if ($ligne->empechement)<span class="ligne-lieu" data-attend>{{ $ligne->empechement }}</span>@endif
        {{-- L'apparence d'un bouton, au téléphone : toute la ligne est déjà le lien. --}}
        @if ($premiere && $adresse)<span class="au-telephone action" aria-hidden="true">Ouvrir la demande</span>@endif
    </div>
    @if ($adresse)<x-public.icone nom="fleche"/>@endif
</li>
