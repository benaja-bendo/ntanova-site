@use(App\Support\AdressesPubliques)
<div class="ed-niveau">
    @if($niveaux[$niveau])
        <a href="{{ AdressesPubliques::annuaire(['niveau' => $niveau]) }}">
            {{ $titre }} <span>· {{ $niveaux[$niveau] }} {{ $niveaux[$niveau] > 1 ? 'sites' : 'site' }}</span>
        </a>
    @else
        <b>{{ $titre }}</b>
    @endif
    <span>{{ $detail }}</span>
</div>
