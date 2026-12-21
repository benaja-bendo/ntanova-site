<a class="ville-dessinee" data-ville="{{ $ville['chemin'] }}" href="{{ $ville['lien'] }}">
    <div>
        @if(request()->routeIs('villes'))<h2>{{ $ville['nom'] }}</h2>@else<h3>{{ $ville['nom'] }}</h3>@endif
        <span>{{ $ville['total'] }} {{ $ville['total'] > 1 ? 'fiches' : 'fiche' }}</span>
        <x-public.icone nom="fleche"/>
    </div>
    @if(in_array($ville['chemin'],['pointe-noire','brazzaville','ouesso'],true))
        <img width="340" height="220" alt="" src="/dessins/ville-{{ $ville['chemin'] }}.svg" loading="lazy">
    @endif
</a>
