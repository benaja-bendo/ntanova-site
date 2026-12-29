<a class="ville-dessinee" data-ville="{{ $ville['chemin'] }}" href="{{ $ville['lien'] }}">
    <div>
        @if(request()->routeIs('villes'))<h2>{{ $ville['nom'] }}</h2>@else<h3>{{ $ville['nom'] }}</h3>@endif
        <span>{{ number_format($ville['total'], 0, ',', "\u{A0}") }} {{ $ville['total'] > 1 ? 'fiches' : 'fiche' }}@if($ville['situes'] > 0 && $ville['situes'] < $ville['total']) · {{ $ville['situes'] }} sur carte @elseif($ville['situes'] === 0 && $ville['total'] > 0) · à localiser @endif</span>
        <x-public.icone nom="fleche"/>
    </div>
    @if(in_array($ville['chemin'],['pointe-noire','brazzaville','ouesso'],true))
        <img width="340" height="220" alt="" src="/dessins/ville-{{ $ville['chemin'] }}.svg" loading="lazy">
    @endif
</a>
