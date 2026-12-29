@use('App\Enums\NiveauPage')
{{-- La carte peut montrer un site hors de la page courante. Deux explications partagées suffisent. --}}
@php($presents = array_map(fn ($etat) => $etat->niveau, $niveaux))
<div class="legende-pages">
    @foreach([[NiveauPage::Verifiee, 'livre'], [NiveauPage::Tenue, 'papillon']] as [$niveau, $dessin])
        @if(($proximite ?? false) || in_array($niveau, $presents, true))
            <button type="button" popovertarget="mention-{{ $niveau->value }}">
                <img src="/build/assets/{{ $dessin }}.svg" width="22" height="17" alt="">
                {{ $niveau === NiveauPage::Tenue ? 'Gérée' : 'Confirmée' }}<span class="hors-ecran"> par l’école</span>
            </button>
            <div class="detail-mention" popover id="mention-{{ $niveau->value }}" role="dialog" aria-labelledby="titre-{{ $niveau->value }}">
                <button type="button" autofocus popovertarget="mention-{{ $niveau->value }}" popovertargetaction="hide" aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                <span class="gravure gravure-{{ $niveau->value }}" aria-hidden="true"></span>
                <h3 id="titre-{{ $niveau->value }}">{{ $niveau === NiveauPage::Tenue ? 'Page gérée par l’école' : 'Page confirmée par l’école' }}</h3>
                <p>{{ $niveau->explication() }}</p>
                <p class="note" data-detail-site hidden></p>
                <a class="lien-icone" href="{{ route('methode') }}/#mentions">Comprendre les mentions<x-public.icone nom="chevron"/></a>
            </div>
        @endif
    @endforeach
</div>
