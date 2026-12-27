@use('App\Actions\Ecoles\ReconnaitreEcole')
{{-- Les deux côtés d'un déplacement : d'où part ce lieu, où il irait, et de quoi reconnaître les lieux de l'autre école. --}}
<div class="comparaison" data-deplacement="{{ $arrivee->id }}">
    <dl class="comparaison-cotes">
        <div><dt>École de départ</dt><dd><strong>{{ $site->institution->nomEtLieux() }}</strong></dd></div>
        <div class="comparaison-propose"><dt>École d’arrivée</dt><dd><strong>{{ $arrivee->nomEtLieux() }}</strong></dd></div>
    </dl>
</div>
<h4><strong>Ce qui change sur la page</strong></h4>
<ul>
    @foreach ($changements as $un)
        <li>{{ $un['quoi'] }} : {{ $un['avant'] }} → <strong>{{ $un['apres'] }}</strong></li>
    @endforeach
</ul>
<h4><strong>{{ $lieux === [] ? 'L’école d’arrivée n’a encore aucun lieu' : 'Les lieux de l’école d’arrivée' }}</strong></h4>
@if ($lieux !== [])
    <p class="indication">Compare l’adresse et la photo : si c’est le même endroit, c’est peut-être une fiche en double, pas un lieu à déplacer.</p>
    @foreach ($lieux as $lieu)
        <div class="titre-ecole">
            @if ($lieu['photo'])
                <img class="size-20 shrink-0 rounded-md object-cover" src="{{ $lieu['photo'] }}" width="80" height="80" loading="lazy" alt="Photo de {{ $lieu['site']->nomEtVille() }}">
            @else
                <x-rond-ecole :ecole="$arrivee"/>
            @endif
            <p class="m-0">
                <a href="{{ route('admin.catalogue.site', $lieu['site']) }}"><strong>{{ $lieu['site']->nomEtVille() }}</strong></a>@if ($lieu['site']->public_number) · nº {{ $lieu['site']->public_number }}@endif · {{ ReconnaitreEcole::etat($lieu['site']) }}<br>
                <span class="indication">{{ implode(' · ', array_filter([implode(', ', array_unique(array_filter([$lieu['site']->neighbourhood, $lieu['site']->district, $lieu['site']->city]))), $lieu['site']->landmark, ...$lieu['raisons']])) }}</span>
            </p>
        </div>
    @endforeach
@endif
<h4><strong>Ce qui suit ce lieu</strong></h4>
