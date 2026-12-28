@php
    $ou = $criteres->valeur('ou');
    $q = $criteres->valeur('q');
@endphp
<section class="aucun">
    <h2>Aucun résultat{{ $q ? ' pour « '.$q.' »' : '' }}{{ $ou ? ' à '.$ou : '' }}</h2>
    <p>Aucune page publiée ne répond à cette recherche. {{ $pistes['raison'] }}</p>
    @if($possibles)
        <p>Vouliez-vous dire :</p>
        <div class="actions" data-vouliez-vous>
            @foreach($possibles as $possible)
                <a class="bouton" href="{{ $possible->affiner([]) }}">{{ $possible->intitule() }}</a>
            @endforeach
        </div>
    @endif
    @if($villes)
        <p>Voir les écoles par ville :</p>
    @endif
    @if($pistes['liens'] || $villes)
        <ul class="pistes-secours">
            @foreach($pistes['liens'] as $piste)
                <li><a href="{{ $piste['lien'] }}">{{ $piste['libelle'] }} <span>{{ $piste['total'] }} {{ $piste['total']>1 ? 'résultats' : 'résultat' }}</span><x-public.icone nom="chevron"/></a></li>
            @endforeach
            @foreach($villes as $ville)
                <li><a href="{{ $ville['lien'] }}">{{ $ville['nom'] }} <span>{{ $ville['total'] }} {{ $ville['total']>1 ? 'fiches' : 'fiche' }}</span><x-public.icone nom="chevron"/></a></li>
            @endforeach
        </ul>
    @endif
    <p class="note">L’annuaire se complète : une école peut exister sans y être encore.</p>
    <div class="actions">
        <a class="bouton secondaire modifier-recherche" href="#q"><x-public.icone nom="crayon"/>Modifier la recherche</a>
        <a class="lien-icone" href="{{ route('annuaire') }}/">Voir tout l’annuaire</a>
    </div>
</section>
