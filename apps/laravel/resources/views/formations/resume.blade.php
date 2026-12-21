@use('App\Support\Enseignement')
@php
    $ancien = $contenu['avant'];
    $nouveau = $contenu['apres'];
@endphp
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
@if (($afficherMotif ?? true) && !empty($contenu['motif']))
    <p><strong>Motif privé</strong><br>{{ $contenu['motif'] }}</p>
@endif
<p class="indication">Renseignement du {{ Enseignement::date($contenu['date']) }}</p>
