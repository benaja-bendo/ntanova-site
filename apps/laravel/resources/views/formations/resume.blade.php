@use('App\Support\Enseignement')
@php
    $ancien = $contenu['avant'];
    $nouveau = $contenu['apres'];
    $vise = $contenu['groupe'] ?? null;
@endphp
@if ($vise)
    <p><strong>{{ $vise['formation'] }}</strong></p>
    @if ($vise['avant'] && $vise['apres'])
        <details>
            <summary>Avant la modification · {{ $vise['avant']['title'] }}</summary>
            @include('formations.seance',['groupe'=>$vise['avant']])
        </details>
    @endif
    @if ($vise['apres'])
        <p><strong>{{ $vise['apres']['title'] }}</strong></p>
        @include('formations.seance',['groupe'=>$vise['apres']])
    @else
        <p class="attention">Le groupe « {{ $vise['avant']['title'] }} » ne figurera plus sur la page.</p>
    @endif
@else
    @if ($ancien)
        <details>
            <summary>Avant la modification · {{ $ancien['title'] }}</summary>
            @include('formations.offre',['offre'=>$ancien])
        </details>
    @endif
    @if ($nouveau)
        <p><strong>{{ $nouveau['title'] }}</strong></p>
        @include('formations.offre',['offre'=>$nouveau])
    @else
        <p class="attention">Le retrait de « {{ $ancien['title'] }} » s’appliquera aussi à ses groupes et tarifs.</p>
    @endif
@endif
@if (($afficherMotif ?? true) && !empty($contenu['motif']))
    <p><strong>Motif privé</strong><br>{{ $contenu['motif'] }}</p>
@endif
<p class="indication">Renseignement du {{ Enseignement::date($contenu['date']) }}</p>
